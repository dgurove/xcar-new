<?php

namespace App\Tasks\Sources;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * «Неразобранное» (14.12.2026, владелец: «в раздел „Из писем“ никто никогда не заходит», «это должна быть задача»): черновик,
 * что почта завела без уверенности, что это предложение (`AutoOffer::unsure`), — разобрать («Это предложение» или «В архив»: метка
 * снята — задача закрыта, `Sync`). С 27.12.2026 — одному человеку по «Кто что делает» (Катя): на всех четверых письма висели по десять
 * дней.
 */
final class Unsorted
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $offers = Offer::where('state', OfferState::Draft)->whereNotNull('unsorted_at')
            ->when($offerIds !== null, fn ($q) => $q->whereIn('id', $offerIds ?: [0]))->get();

        return $offers->map(fn (Offer $o) => new Draft(key: 'unsorted:'.$o->id, kind: Kind::Unsorted, title: 'Разобрать письма: '.$o->title(),
            offerId: $o->id, vendorId: $o->vendor_id, since: $o->unsorted_at))->values()->all();
    }
}
