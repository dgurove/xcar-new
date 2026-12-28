<?php

namespace App\Tasks\Sources;

use App\Offers\PriceTalk;
use App\Support\Money;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * «Ответить по цене» (28.12.2026, `Offers\PriceTalk`): менеджер назвал цену или согласился на нашу — срочная задача тому, кто в «Кто что
 * делает» ведёт переоценку. Дело шага она не заменяет: письма и сроки сделки идут своей задачей (`Sync::plan`). Ход менеджера — задачи нет.
 */
final class PriceTalks
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        return PriceTalk::whereIn('state', [PriceTalk::PROPOSED, PriceTalk::AGREED])->when($offerIds !== null, fn ($q) => $q->whereIn('offer_id', $offerIds ?: [0]))
            ->with(['deal.offer', 'deal.contract'])->get()->filter->holds()
            ->map(fn (PriceTalk $t) => new Draft(key: 'price-talk:'.$t->id.':'.$t->state, kind: Kind::PriceTalk,
                title: $t->state === PriceTalk::AGREED ? 'Вознаграждение и подбор, цена '.Money::rub($t->price) : 'Ответить по цене '.Money::rub($t->price),
                offerId: $t->offer_id, dealId: $t->deal_id, vendorId: $t->deal->offer->vendor_id, since: $t->moved_at))->values()->all();
    }
}
