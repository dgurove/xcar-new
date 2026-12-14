<?php

namespace App\Tasks\Sources;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Tasks\Draft;
use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Users\User;

/**
 * «Неразобранное» (14.12.2026, владелец: «в раздел „Из писем“ никто никогда не заходит», «это должна быть задача для всех»): черновик,
 * что почта завела без уверенности, что это предложение (`AutoOffer::unsure`), — задача каждому сотруднику, делает тот, кто первым
 * разберёт («Это предложение» или «В архив»: метка снята — задача закрыта, `Sync`).
 */
final class Unsorted
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $offers = Offer::where('state', OfferState::Draft)->whereNotNull('unsorted_at')
            ->when($offerIds !== null, fn ($q) => $q->whereIn('id', $offerIds ?: [0]))->get();
        if ($offers->isEmpty()) {
            return [];
        }
        // Все сотрудники, кроме владельца (как «Всё нераспределённое», `Owners::fallback`).
        $all = array_values(array_diff(Owners::staffIds(), User::whereIn('id', Owners::staffIds())->get()->filter->isOwner()->pluck('id')->map(fn ($id) => (int) $id)->all()));

        return $offers->map(fn (Offer $o) => new Draft(key: 'unsorted:'.$o->id, kind: Kind::Unsorted, title: 'Разобрать письма: '.$o->title(),
            offerId: $o->id, vendorId: $o->vendor_id, since: $o->unsorted_at, users: $all))->values()->all();
    }
}
