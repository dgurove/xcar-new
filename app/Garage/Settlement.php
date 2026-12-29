<?php

namespace App\Garage;

/**
 * Расклад по машине — одна логика на экран машины, список расчётов и счёт.
 *
 * вложено = отдали за + все расходы; прибыль = цена продажи − вложено;
 * вознаграждение менеджеру считаем мы, остальное нам.
 * К оплате нам = цена продажи − расходы менеджера − вознаграждение: свои траты и вознаграждение менеджер получает не от нас
 * (18.11.2026: выплат менеджерам нет), кто бы ни платил по счёту — он сам или его покупатель. Наши расходы в долг не идут —
 * они уменьшают только нашу прибыль.
 */
final class Settlement
{
    public static function of(Car $car): array
    {
        $mine = $car->spent(Payer::Manager);
        $ours = $car->spent(Payer::Xcar);
        $profit = $car->profit();
        // Совкомбанк — вознаграждение у сделки (`Deal::suggestedCommission` при «Продаю»), у машины его нет.
        // У покупателя с гаражом оно уже вычтено из прибыли (`Car::profit` от счёта его клиенту).
        $fee = $car->forBuyer() ? 0.0 : (float) ($car->settledByDeal() ? $car->deal->commission : $car->commission);

        return [
            'manager_costs' => $mine,
            'our_costs' => $ours,
            'base' => $car->base(),
            'invested' => $car->invested(),
            'profit' => $profit,
            'fee' => $fee,
            'ours' => $profit === null ? null : round($profit - $fee, 2),
            'due' => $car->sold_price === null || ! $car->manager_id ? null : round($car->sold_price - $mine - $fee, 2),
        ];
    }
}
