<?php

namespace App\Tasks\Sources;

use App\Offers\Bid;
use App\Offers\Offer;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Tasks\Draft;
use App\Tasks\Kind;
use Illuminate\Support\Carbon;

/**
 * «Принять по нашей цене» (24.12.2026, владелец по Z691/046/10462/26: «чтобы задача красным горела у Андрея»): менеджер согласился на
 * контрпредложение (`Bid::AGREED_SQL`), сделку открывает человек — «Принять» и письмо поставщику. Срочная и просроченная с самого
 * согласия, поэтому сразу в красном счётчике; делает её тот, кто ведёт «Выбрать подтверждения» (`Owners::for`). Из пачки «Выбрать
 * подтверждения» такая машина уходит. Закрывается сама: приняли, отклонили.
 */
final class AgreedBids
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        return Offer::query()->whereRaw(Bid::AGREED_SQL)->when($offerIds !== null, fn ($q) => $q->whereIn('offers.id', $offerIds ?: [0]))
            ->with('activeBids')->get()->map(function (Offer $o) {
                $bid = $o->activeBids->first(fn (Bid $b) => $b->agreed());
                $since = self::since($o, $bid);

                return new Draft(key: 'agreed:'.$o->id, kind: Kind::AcceptAgreed, title: 'Принять по нашей цене '.Money::rub($bid->amount),
                    offerId: $o->id, vendorId: $o->vendor_id, since: $since, due: $since, ownDue: true);
            })->values()->all();
    }

    /** Когда согласился — из «Истории»; отказ от прежней сделки позже — с отказа: до него принимать было некуда. */
    private static function since(Offer $offer, Bid $bid): Carbon
    {
        $said = OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::Counter->value)->where('payload->bid_id', $bid->id)
            ->where('payload->state', 'accepted')->max('created_at');
        $at = $said ? Carbon::parse($said) : $bid->updated_at;

        return $offer->refused_at?->gt($at) ? $offer->refused_at : $at;
    }
}
