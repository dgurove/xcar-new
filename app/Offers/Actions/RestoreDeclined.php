<?php

namespace App\Offers\Actions;

use App\Garage\Actions\ReserveCar;
use App\Garage\Car as GarageCar;
use App\Logistics\Events\TransportMoved;
use App\Logistics\Point;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\Bid;
use App\Offers\BidState;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Stage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Восстановить» после «Поставщик отказал» (30.11.2026, владелец: «бывает, поставщик говорит, что передумали отменять»;
 * Voyah AC26K167284): сделка снова идёт у того же менеджера, на шаге, с которого её закрыли отказом; его подтверждение
 * снова принято, машина — в прежнем состоянии (обычно «Идёт сделка»). Вывоз, снятый вместе с отказом (`DeclineBySupplier`
 * `dropPickup`, `CancelDeal`), снова открыт — без исполнителя: кто везёт, решают заново. Погашенные счета не возвращаются —
 * их выставляют снова, как обычно. Вместо «Удалить навсегда» у плашки отказа: удаляют только из «Архива».
 */
final class RestoreDeclined
{
    public function __construct(private EnterStage $enter) {}

    public static function allows(Offer $offer, ?User $by): bool
    {
        return (bool) $by?->canEditDeals() && $offer->state === OfferState::Cancelled && $offer->declinedDeal
            && $offer->declinedDeal->closed_at && ! Deal::where('offer_id', $offer->id)->active()->exists();
    }

    public function __invoke(Offer $offer, User $by): Deal
    {
        return DB::transaction(function () use ($offer, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($offer, $by)) {
                throw ValidationException::withMessages(['state' => 'Восстановить можно только сделку, закрытую отказом поставщика']);
            }
            $deal = Deal::whereKey($offer->declinedDeal->id)->lockForUpdate()->firstOrFail();
            $closed = $deal->closed_at->copy();
            // Шаг и состояние до отказа — по «Истории» в ту же минуту.
            $near = fn ($q) => $q->where('offer_id', $offer->id)->whereBetween('created_at', [$closed->copy()->subMinute(), $closed->copy()->addMinute()]);
            $entered = $near(OfferEvent::query())->where('type', OfferEventType::StageEntered->value)->latest('id')->first();
            $stage = Stage::find((int) ($entered?->payload['from_id'] ?? 0));
            $changed = $near(OfferEvent::query())->where('type', OfferEventType::StateChanged->value)->latest('id')->first();
            $was = OfferState::tryFrom((string) ($changed?->payload['from'] ?? '')) ?? OfferState::Sold;

            $deal->activate(['close_reason' => null, 'close_note' => null]);
            if ($deal->bid_id) {
                Bid::whereKey($deal->bid_id)->update(['state' => BidState::Accepted, 'decided_at' => now(), 'decided_by' => $by->id]);
            }
            $offer->forceFill(['state' => $was])->save();
            $offer->log(OfferEventType::StateChanged, $by, ['from' => OfferState::Cancelled->value, 'to' => $was->value, 'restored' => true]);

            $pickup = null;
            if ($offer->car_id && ! Transport::openFor($offer)) {
                $pickup = Transport::where('car_id', $offer->car_id)->where('state', TransportState::Cancelled)
                    ->whereBetween('cancelled_at', [$closed->copy()->subMinute(), $closed->copy()->addMinute()])->latest('id')->first();
                $pickup?->update(['state' => TransportState::New, 'cancelled_at' => null, 'cancel_reason' => null]);
            }
            $this->garage($deal->fresh(['buyer']), $offer, $by);
            if ($stage) {
                ($this->enter)($offer->fresh(), $stage, $by, ['label' => 'Поставщик передумал'], back: true);
            }
            $offer->log(OfferEventType::Note, $by, ['text' => 'Восстановлено после отказа поставщика'.($stage ? ': «'.$stage->name.'»' : '').($pickup ? ', вывоз снова ждёт исполнителя' : '')]);
            if ($pickup) {
                DB::afterCommit(fn () => TransportMoved::dispatch($pickup->fresh(), $by, 'reopened'));
            }

            return $deal->fresh();
        });
    }

    /**
     * Гаражная: строку гаража отказ снял (`CancelDeal` — ждущую без расходов), без неё машины нет в «Гараже» менеджера
     * (04.12.2026: сделка 345 Романа Мирошникова шла с 30.11 без машины в гараже). Встаёт снова «Ждёт машину»
     * (`ReserveCar`; покупателю с гаражом — его прежняя «Отдаём за» из «Истории», `heldFor`), вывоз снова везёт к нему.
     */
    public function garage(Deal $deal, Offer $offer, ?User $by): void
    {
        if (! $deal->isGarage() || ! $deal->buyer_id || GarageCar::where('offer_id', $offer->id)->exists()) {
            return;
        }
        app(ReserveCar::class)($deal, $by, $deal->buyer?->holdsAsBuyer() ? $this->heldFor($offer) : null);
        $open = Transport::openFor($offer);
        if ($open && ! $open->taken() && $open->destination === null) {
            $open->update(['destination' => Point::Keeper]);
        }
    }

    /**
     * «Отдаём за» последнего держателя из «Истории» (29.12.2026): правка цены, «Передать…» или само принятие, смотря что было последним.
     * Не называли — null. Значение берём из записи: `value('payload->…')` у модели всегда null, и цена терялась.
     */
    private function heldFor(Offer $offer): ?int
    {
        $events = OfferEvent::where('offer_id', $offer->id)->whereNull('purchase_car_id')
            ->whereIn('type', [OfferEventType::BidAccepted->value, OfferEventType::Garage->value])->latest('id')->get();
        foreach ($events as $event) {
            $p = $event->payload ?? [];
            $price = match (true) {
                $event->type === OfferEventType::BidAccepted => $p['buyer_price'] ?? false,
                ($p['do'] ?? null) === 'buyer_price' => $p['amount'] ?? false,
                ($p['do'] ?? null) === 'holder' && isset($p['to']) => $p['price'] ?? false,
                default => null,
            };
            if ($price !== null) {
                return $price === false ? null : (int) $price;
            }
        }

        return null;
    }
}
