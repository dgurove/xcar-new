<?php

namespace App\Offers\Actions;

use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\BidState;
use App\Offers\Debts\Freezes;
use App\Offers\Events\BidPlaced;
use App\Offers\ExtraWant;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Подтверждение менеджера: для покупателя — с ценой не ниже порога, в гараж — без цены (там, где у предложения стоит
 * «Можно в гараж»). Живое подтверждение у человека одно: новое, любого вида, заменяет прежнее. В сделке, открытой
 * менеджеру белым списком, подтверждение встаёт резервом рядом с идущей сделкой.
 */
final class PlaceBid
{
    /**
     * Ниже допустимого (`Offer::hardMinBid`). Сколько — не пишем никому и никак (владелец 10.10.2026: «какой минимум писать
     * явно нельзя, ни менеджерам, ни покупателям»).
     */
    public const TOO_LOW = 'Цена недопустимая';

    /** Ниже порога (`Offer::minBid`) — можно, но переспрашиваем (26.10.2026); без JS форма вернётся с этой ошибкой. */
    /** Вдвое выше цены продажи — лишний ноль? Отправить можно, переспросив (`Offer::bidZone` — `high`). */
    public const CHECK_AMOUNT = 'Цена больше чем вдвое выше цены продажи. Если сумма верна, подтвердить ещё раз';

    public const NEEDS_CONSENT = 'Такая цена требует дополнительного согласования с поставщиком. Подтвердить ещё раз?';

    /** @param list<int|string> $extra  «Доп. запрос…» в подтверждении (27.11.2026, `ExtraWant`): что запросить, если примут */
    public function __invoke(Offer $offer, User $by, ?int $amount, ?string $comment = null, BidKind $kind = BidKind::Buyer, bool $lowOk = false, array $extra = []): Bid
    {
        if (! $by->canBid()) {
            throw ValidationException::withMessages(['amount' => 'Подтверждать ценой здесь нельзя']);
        }
        // Аккаунт заморожен за долги по сделкам (01.12.2026, `Offers\Debts\Freezes`): подтверждать нельзя нигде.
        Freezes::guard($by);
        // Круг видимости, без «своего подтверждения»: прежняя цена не даёт подтверждать заново вне круга.
        if (! Offer::whereKey($offer->id)->visibleTo($by)->exists() && ! $offer->isAskedOf($by)) {
            throw ValidationException::withMessages(['amount' => 'Это предложение не открыто']);
        }

        // Галки — только у менеджера с кнопкой, только из шаблонов доп. запроса.
        $extra = $by->extra_ask_button ? ExtraWant::only($extra) : [];

        return DB::transaction(function () use ($offer, $by, $amount, $comment, $kind, $lowOk, $extra) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            if (! $offer->bidsOpen() && ! $offer->canBidInDeal($by)) {
                throw ValidationException::withMessages(['amount' => 'Приём подтверждений закрыт']);
            }
            // Согласился на нашу цену (`Bid::agreed`), а приём открыли снова — заново не подтверждает.
            if ($offer->bids()->where('state', BidState::Active)->where('user_id', $by->id)->where('ours', false)->get()->contains(fn (Bid $b) => $b->agreed())) {
                throw ValidationException::withMessages(['amount' => 'Цена уже согласована, ждёт решения']);
            }
            if ($kind === BidKind::Garage) {
                if (! $offer->garageAllowedFor($by)) {
                    throw ValidationException::withMessages(['amount' => 'Это ТС в гараж не берут']);
                }
                $amount = null;
            } else {
                if (! $amount) {
                    throw ValidationException::withMessages(['amount' => 'Нужна цена']);
                }
                self::checkZone($offer, $amount, $lowOk);
            }

            return self::record($offer, $by, $by, $amount, $comment, $kind, $extra);
        });
    }

    /** Цена подтверждения по зонам `Offer::bidZone`: недопустимую — нет, ниже порога — только с согласием. */
    public static function checkZone(Offer $offer, int $amount, bool $lowOk): void
    {
        $zone = $offer->bidZone($amount);
        if ($zone === 'bad') {
            throw ValidationException::withMessages(['amount' => self::TOO_LOW]);
        }
        if (in_array($zone, ['low', 'high'], true) && ! $lowOk) {
            throw ValidationException::withMessages(['amount' => $zone === 'high' ? self::CHECK_AMOUNT : self::NEEDS_CONSENT, 'low' => '1']);
        }
    }

    /**
     * Записать живое подтверждение менеджера, прежнее его — отозвать. Общий шаг с `PlaceBidFor` (админ за менеджера:
     * $by — админ, `placed_by`). Вызывать под замком строки предложения.
     */
    public static function record(Offer $offer, User $manager, User $by, ?int $amount, ?string $comment, BidKind $kind, array $extra = [], bool $ours = false): Bid
    {
        // «Себе» (08.12.2026): `user_id` — кто внёс, сотрудник; оно всегда «внесено сотрудником».
        $staff = $ours || ! $manager->is($by);
        // Прежнее живое — заменено, а не отозвано: менеджер видел у старой цены «Отозвано» и не понимал, что случилось. «Себе» на
        // машину одно, кто бы его ни внёс.
        $offer->bids()->where('state', BidState::Active)->when($ours, fn ($q) => $q->where('ours', true), fn ($q) => $q->where('user_id', $manager->id)->where('ours', false))
            ->update(['state' => BidState::Replaced]);
        // Закупочная на момент его подтверждения (15.10.2026, 28.10.2026 владелец: «за менеджером — когда он подтвердил»):
        // с ней он придёт в сделку; правка закупочной потом его не касается, новые подтверждения — с новой.
        $bid = $offer->bids()->create(['user_id' => $manager->id, 'placed_by' => $staff ? $by->id : null, 'kind' => $kind, 'amount' => $amount, 'comment' => $comment, 'state' => BidState::Active,
            'cost' => $offer->floor_price, 'extra_picks' => $extra ?: null, 'ours' => $ours]);
        $offer->log(OfferEventType::BidPlaced, $by, ['bid_id' => $bid->id, 'amount' => $amount, ...($kind === BidKind::Garage ? ['garage' => true] : []),
            ...($ours ? ['by_staff' => true, 'ours' => true] : ($staff ? ['by_staff' => true, 'manager' => $manager->name] : []))]);
        BidPlaced::dispatch($bid, $by, $staff);

        return $bid;
    }
}
