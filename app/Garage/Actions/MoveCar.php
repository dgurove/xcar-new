<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Events\GarageChanged;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Перевести машину на другой этап гаража. Менеджер — только вперёд кнопкой своего этапа («Готова»). Сотрудник — между
 * подготовкой, «Готова» и продажей в обе стороны (05.10.2026, владелец: «у админа нет возможности в CRM двигать машину
 * по шагам»). «Ждёт машину» кончает вывоз (`StartPrepOnArrival`), продажу и расчёт — свои действия. В продажу — только
 * когда сделка со страховой закрыта (06.10.2026): до того машина «Готова» и встаёт в продажу сама (`CloseGarageDeal`).
 */
final class MoveCar
{
    public function __invoke(Car $car, CarState $to, User $by): Car
    {
        if ($car->state === $to) {
            throw ValidationException::withMessages(['car' => 'ТС уже на этапе «'.$to->label().'»']);
        }
        if ($by->garageStaff()) {
            if (! $car->state->isWorking() || ! $to->isWorking() || $car->isFrozen()) {
                throw ValidationException::withMessages(['car' => 'С этапа «'.$car->state->label().'» на «'.$to->label().'» перевести нельзя']);
            }
        } else {
            if ($car->manager_id !== $by->id) {
                throw ValidationException::withMessages(['car' => 'Это чужое ТС']);
            }
            if (($car->state->advance()[0] ?? null) !== $to) {
                throw ValidationException::withMessages(['car' => 'С этапа «'.$car->state->label().'» на «'.$to->label().'» перевести нельзя']);
            }
        }
        // «Готова» без открытой сделки — сразу в продажу: ждать нечего.
        if ($to === CarState::Ready && ! $car->papersPending()) {
            $to = CarState::Selling;
        }
        if ($to === CarState::Selling && $car->papersPending()) {
            throw ValidationException::withMessages(['car' => 'Документы со страховой ещё не закрыты. После этого ТС попадёт в продажу автоматически']);
        }
        $car->moveTo($to, by: $by);
        GarageChanged::dispatch($car);

        // Ход в чате (03.12.2026, `ManagerSays`): «Готова», «Подготовка»…
        \App\Chats\ManagerSays::garage($car, $by, $to->label());

        return $car;
    }
}
