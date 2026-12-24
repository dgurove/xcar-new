<?php

namespace App\Offers\Actions;

use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Support\Money;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «На аукцион…» у идущей сделки менеджера (24.12.2026, Алина по 805607/2026: поставщика попросили передать ТС на аукцион
 * письмом, а в CRM оставалась сделка менеджера на 490 000 — счёт вставал на его сумму, 238 333 окно денег не принимало, кнопки не было
 * ни у кого). Прежняя сделка отменяется (неоплаченный счёт аннулируется), та же машина — сделкой аукциона на сумму договора комиссии,
 * шаг «Запрос покупателя у поставщика» (`SendToAuction` → `SellToOutsideBuyer::open`). Админ и модератор, как «Отказ от сделки…».
 * Обратно — «Отменить аукцион…» (`UndoAuctionTransfer`).
 */
final class TransferToAuction
{
    public const SAY = 'ТС передано на аукцион';

    public const NOTE = 'Передали на аукцион';

    public function __construct(private ChangeOfferState $change, private SendToAuction $send) {}

    /** Идущая сделка менеджера у вендора по комиссии, в маршруте которого есть «Запрос покупателя у поставщика». */
    public static function allows(Offer $offer, ?User $user): bool
    {
        return RefuseDeal::allows($offer, $user) && ! $offer->deal->parallel && (bool) $offer->vendor?->isCommission()
            && SellToOutsideBuyer::askStage($offer) !== null;
    }

    /** Что мешает передать — словами в шторке вместо кнопки; ничего — null. */
    public static function blocked(Offer $offer): ?string
    {
        $deal = $offer->deal;

        return match (true) {
            ! $offer->floor_price => 'Сначала нужна закупочная, это сумма договора комиссии',
            RefuseDeal::supplierPaid($deal) => 'Поставщику уже заплатили, на аукцион не передать',
            self::paid($deal) => 'По сделке уже есть оплата, сначала нужно решить с ней в «Оплатах»',
            default => null,
        };
    }

    public function __invoke(Offer $offer, User $by, ?string $say = null): Deal
    {
        return DB::transaction(function () use ($offer, $by, $say) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($offer, $by)) {
                throw ValidationException::withMessages(['auction' => 'Эту сделку на аукцион не передать']);
            }
            if ($why = self::blocked($offer)) {
                throw ValidationException::withMessages(['auction' => $why]);
            }
            $was = $offer->deal;
            $manager = $was->buyer;
            $offer = ($this->change)($offer, OfferState::Draft, $by);
            $was->fresh()->forceFill(['close_note' => self::NOTE])->save();
            $offer->log(OfferEventType::Note, $by, ['text' => 'Сделка отменена ('.$manager->shortName().', '.Money::rub((int) $was->amount).'): передали на аукцион']);
            // Письмо «прошу передать» — окном письма, а не само (08.12.2026), его открывает контроллер.
            $this->send->now($offer->fresh(), $by, letter: false);
            if (filled($say)) {
                DB::afterCommit(fn () => app(PlatformMessage::class)(app(OpenChat::class)($offer->fresh(), $manager, greet: false), trim($say)));
            }

            return Deal::where('offer_id', $offer->id)->active()->where('via', 'auction')->firstOrFail();
        });
    }

    /** Деньги по сделке: пришли или менеджер сообщил об оплате — сделку молча не снять. */
    private static function paid(Deal $deal): bool
    {
        return $deal->credited() > 0 || $deal->issuedInvoices()->where(fn ($q) => $q->where('paid', '>', 0)->orWhereHas('claims'))->exists();
    }
}
