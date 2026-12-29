<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\Cost;
use App\Garage\Events\GarageChanged;
use App\Garage\Payer;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Расход по машине: что, сколько, когда. Менеджер пишет свой — из своего кармана, пока машина у него. Сотрудник —
 * с принятия (наш эвакуатор) и выбирает, кто платил (06.10.2026: «добавлять, убирать, корректировать» — и расходы
 * менеджера с его слов); выбор обязателен, у машины без менеджера — мы.
 */
final class AddCost
{
    public function __invoke(Car $car, array $data, User $by): Cost
    {
        if ($car->isFrozen()) {
            throw ValidationException::withMessages(['amount' => 'По ТС выставлен счёт: сначала его нужно аннулировать']);
        }
        $staff = $by->garageStaff();
        if (! $staff && ! $car->state->isWorking()) {
            throw ValidationException::withMessages(['amount' => 'Расходы можно внести, когда ТС в гараже']);
        }
        // Кто платил — сотрудник выбирает сам, отметки по умолчанию нет (04.12.2026: «Мы» стояло само, и расход менеджера с его
        // слов уходил в наши — ему в расчёте не возвращался). Без менеджера у машины — только мы.
        $payer = $staff ? Payer::tryFrom((string) ($data['paid_by'] ?? '')) : Payer::Manager;
        if (! $car->manager_id) {
            $payer = Payer::Xcar;
        }
        if (! $payer) {
            throw ValidationException::withMessages(['paid_by' => 'Кто платил']);
        }
        if ($payer === Payer::Manager) {
            $car->guardHolderCost($by, (float) $data['amount']);
        }
        $cost = $car->costs()->create([
            'title' => $data['title'],
            'amount' => $data['amount'],
            'spent_at' => $data['spent_at'] ?? now()->toDateString(),
            'payer' => $payer,
            'created_by' => $by->id,
        ]);
        $car->log($by, ['do' => 'cost', 'title' => $cost->title, 'amount' => $cost->amount, 'payer' => $payer->value]);
        Car::resyncHolder($car->fresh(), $by);
        GarageChanged::dispatch($car);

        // Ход в чате (03.12.2026, `ManagerSays`): «Расход: ремонт 12 000 ₽».
        \App\Chats\ManagerSays::garage($car, $by, 'Расход: '.mb_strtolower((string) $cost->title).' '.\App\Support\Money::rub((float) $cost->amount));

        return $cost;
    }
}
