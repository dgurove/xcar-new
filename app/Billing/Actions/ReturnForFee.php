<?php

namespace App\Billing\Actions;

use App\Billing\FeeGate;
use App\Garage\CarState;
use App\Offers\Deal;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Position;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Закрытая с неоплаченным подбором сделка — снова идёт, сразу на «Оплате подбора» (25.12.2026, владелец: «вернуть все»). Не «Вернуть в
 * работу» (`ReopenDeal`): договор, даты, оплаты и вывоз не трогаются, ждать осталось только подбор. Тихо: ни уведомлений,
 * ни сообщений в чат. Оплатят — закроется сама (`FeeGate`).
 */
final class ReturnForFee
{
    public function __construct(private EnterStage $enter) {}

    /** Почему вернуть нельзя; null — можно. */
    public static function refuses(Deal $deal): ?string
    {
        return match (true) {
            $deal->state !== DealState::Done => 'сделка не закрыта',
            $deal->isAuction() => 'продана на аукционе',
            ! in_array($deal->offer?->state, [OfferState::Delivered, OfferState::Garage], true) => 'ТС уже в другом состоянии',
            Deal::where('offer_id', $deal->offer_id)->whereKeyNot($deal->id)->active()->exists() => 'по ТС идёт другая сделка',
            ! FeeGate::owes($deal) => 'подбор оплачен или его нет',
            self::stage($deal) === null => 'в маршруте нет шага «'.FeeGate::PAY_STAGE.'»',
            default => null,
        };
    }

    private static function stage(Deal $deal): ?Stage
    {
        $at = Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)->with('stage')->first()?->stage;

        return $at ? FeeGate::stage($at->workflow_id) : null;
    }

    public function __invoke(Deal $deal, User $by): Deal
    {
        return DB::transaction(function () use ($deal, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            if ($why = self::refuses($deal)) {
                throw ValidationException::withMessages(['deal' => $why]);
            }
            $to = self::stage($deal);
            $offer = Offer::whereKey($deal->offer_id)->lockForUpdate()->firstOrFail();
            $from = $offer->state;
            $deal->activate(['manager_done_at' => null]);
            $offer->forceFill(['state' => OfferState::Sold])->save();
            $offer->log(OfferEventType::StateChanged, $by, ['from' => $from->value, 'to' => OfferState::Sold->value, 'reopen' => true]);
            // «Расчёт закрыт» поставило закрытие (`CloseGarageDeal`): без цены продажи её ещё называть менеджеру («Продаю»), с ценой — продана.
            if ($car = $deal->garageCar()->where('state', CarState::Settled)->first()) {
                $car->sold_price === null ? $car->moveTo(CarState::Selling, ['sold_at' => null], $by) : $car->moveTo(CarState::Sold, by: $by);
            }
            ($this->enter)($offer->fresh(), $to, $by, ['label' => 'Подбор не оплачен', 'quiet' => true], back: true);

            // Ссылка уже у менеджера — его просьба на шаге, но без уведомления и сообщения (вход тихий и сам её не ставит).
            $position = Position::where('offer_id', $offer->id)->where('track', Track::Sale)->firstOrFail();
            if ($position->waits_for === null && $deal->buyer_id && FeeGate::gap($deal) === null) {
                Requirement::askFor($deal->fresh(), $to, $position);
            }

            return $deal->fresh();
        });
    }
}
