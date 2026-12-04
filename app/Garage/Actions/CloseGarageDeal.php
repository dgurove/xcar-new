<?php

namespace App\Garage\Actions;

use App\Garage\CarState;
use App\Garage\Cost;
use App\Garage\Events\GarageChanged;
use App\Garage\GaragePayer;
use App\Garage\Payer;
use App\Offers\Deal;
use App\Users\User;

/**
 * Маршрут гаражной сделки дошёл до конца — бумаги со страховой закрыты (06.10.2026: где машина, решает вывоз, а не
 * сделка). Подготовленная машина («Готова») сама встаёт в продажу. Поставщику платил менеджер — его оплата встаёт
 * расходом сама, на закупочную (решение владельца 03.10.2026), на каком бы этапе машина ни была.
 */
final class CloseGarageDeal
{
    public function __invoke(Deal $deal, ?User $by = null): void
    {
        $car = $deal->garageCar()->first();
        if (! $car) {
            return;
        }
        // Совкомбанк (`namesBuyer`): машину продали через сделку — счёт ПРАЙМ покупателю оплачен, ПРАЙМ заплатил поставщику.
        // Расхода на закупочную у менеджера нет, расчёт по машине закрыт этим же.
        // «Покупатель потом» (`buyerLater`, 04.12.2026): цену и покупателя называют в сделке, «Продана» гаража не нажимают —
        // закрыли сделку, значит продали: расчёт по машине закрыт с какого бы этапа она ни была (иначе висела «В продаже»).
        if ($deal->namesBuyer()) {
            if ($car->state === CarState::Sold) {
                $car->moveTo(CarState::Settled, by: $by);
            } elseif ($deal->buyerLater() && $car->state !== CarState::Settled) {
                $car->moveTo(CarState::Settled, ['sold_price' => $car->sold_price ?? $deal->salePrice(), 'sold_at' => $car->sold_at ?? $deal->closed_at ?? now()], $by);
            }
            GarageChanged::dispatch($car);

            return;
        }
        if ($deal->garage_payer === GaragePayer::Manager && $deal->cost && ! $car->costs()->where('kind', Cost::SUPPLIER)->exists()) {
            $car->costs()->create([
                'title' => 'Оплата поставщику',
                'amount' => $deal->cost,
                'spent_at' => now()->toDateString(),
                'payer' => Payer::Manager,
                'kind' => Cost::SUPPLIER,
                'created_by' => $by?->id,
            ]);
        }
        if ($car->state === CarState::Ready) {
            $car->moveTo(CarState::Selling, by: $by);
        }
        GarageChanged::dispatch($car);
    }
}
