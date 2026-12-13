<?php

namespace App\Tasks\Sources;

use App\Garage\Car;
use App\Garage\CarState;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * Гараж после продажи (13.12.2026): машину продали, а счёта нет — выставить счёт менеджеру или закрыть расчёт (то же условие,
 * что кнопка `GarageView` «Выставить счёт» / «Закрыть расчёт»). Сделка Совкомбанка, где покупателя назвали в сделке, — не здесь.
 */
final class Garage
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $cars = Car::where('state', CarState::Sold)->whereNull('invoice_id')
            ->when($offerIds !== null, fn ($q) => $q->whereIn('offer_id', $offerIds ?: [0]))
            ->with(['offer.vendor', 'deal.offer.vendor', 'deal.contract', 'deal.garageCar', 'deal.invoices'])->get();
        $out = [];
        foreach ($cars as $car) {
            if (! $car->offer || $car->settledByDeal()) {
                continue;
            }
            $out[] = new Draft(key: 'garage:'.$car->id.':settle', kind: Kind::GarageAfter,
                title: $car->manager_id ? 'Гараж продан: выставить счёт менеджеру' : 'Гараж продан: закрыть расчёт',
                offerId: $car->offer_id, dealId: $car->deal_id, vendorId: $car->offer->vendor_id, since: $car->sold_at ?? $car->stage_at);
        }

        return $out;
    }
}
