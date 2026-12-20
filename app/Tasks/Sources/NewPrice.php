<?php

namespace App\Tasks\Sources;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * «Новая цена продажи» (20.12.2026, владелец: «задачу ему поставить и везде уведомление прислать, чтобы он срочно новую цену продажи
 * определил»): машина на шаге `AskNewPrice` — срочная задача (`Kind::NewPrice`, пуш и Telegram сразу) тому, кто в «Кто что делает»
 * ведёт этот вид, иначе «Всё нераспределённое» (Андрей). Закрывается сама: выставили по новой цене, отказались, отдали.
 */
final class NewPrice
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        return Offer::where('state', OfferState::Open)->whereNotNull('new_price_at')->with('car')
            ->when($offerIds !== null, fn ($q) => $q->whereIn('id', $offerIds ?: [0]))->get()
            ->map(fn (Offer $o) => new Draft(key: 'new-price:'.$o->id, kind: Kind::NewPrice, title: 'Новая цена продажи: '.$o->title(),
                offerId: $o->id, vendorId: $o->vendor_id, since: $o->new_price_at))->values()->all();
    }
}
