<?php

namespace App\Offers\Actions;

use App\Notifications\PriceDropNotice;
use App\Offers\Offer;
use App\Offers\OfferState;
use Illuminate\Support\Facades\Notification;

/**
 * Цену продажи открытого предложения снизили (30.11.2026, владелец: «я понизил цену — приходит уведомление, что цена ниже
 * стала?» — не приходило): всем менеджерам, кому машина уже открыта (`NoBidsAlarm::audience`), «Цена снижена». Любая дверь —
 * «Снизить цену», «Изменить» в «Ценах», окно — через `UpdateOffer`. Приём закрыт — некому подтверждать, не шлём.
 */
final class NotifyPriceDrop
{
    /** Возвращает, скольким ушло. */
    public function __invoke(Offer $offer, int $from): int
    {
        if ($offer->state !== OfferState::Open || ! $offer->bidsOpen() || ! $offer->asking_price || $offer->asking_price >= $from || $offer->is_demo) {
            return 0;
        }
        $users = NoBidsAlarm::audience($offer);
        Notification::send($users, new PriceDropNotice($offer, $from));

        return $users->count();
    }
}
