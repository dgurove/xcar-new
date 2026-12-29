<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\Cost;
use App\Garage\Events\GarageChanged;
use App\Garage\Payer;
use App\Users\User;

/**
 * Поправить расход: что, сколько, когда. Кто платил — правит только сотрудник (кроме «Оплаты поставщику»: она
 * всегда менеджера); у машины без менеджера — только мы.
 */
final class UpdateCost
{
    public function __invoke(Cost $cost, array $data, ?User $by = null): Cost
    {
        $payer = $by?->garageStaff() && ! $cost->isSupplier() ? (Payer::tryFrom((string) ($data['paid_by'] ?? '')) ?? $cost->payer) : $cost->payer;
        if ($payer === Payer::Manager && ! $cost->car->manager_id) {
            $payer = Payer::Xcar;
        }
        if ($payer === Payer::Manager && ! $cost->isSupplier()) {
            $cost->car->guardHolderCost($by, (float) $data['amount'] - ($cost->payer === Payer::Manager ? (float) $cost->amount : 0));
        }
        $cost->update(['title' => $data['title'], 'amount' => $data['amount'], 'spent_at' => $data['spent_at'] ?? $cost->spent_at, 'payer' => $payer]);
        $cost->car->log($by, ['do' => 'cost_edit', 'title' => $cost->title, 'amount' => $cost->amount, 'payer' => $payer->value]);
        Car::resyncHolder($cost->car->fresh(), $by);
        GarageChanged::dispatch($cost->car);

        // Ход в чате (03.12.2026, `ManagerSays`).
        \App\Chats\ManagerSays::garage($cost->car, $by, 'Расход изменён: '.mb_strtolower((string) $cost->title).' '.\App\Support\Money::rub((float) $cost->amount));

        return $cost;
    }
}
