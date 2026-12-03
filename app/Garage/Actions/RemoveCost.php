<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\Cost;
use App\Garage\Events\GarageChanged;
use App\Users\User;

final class RemoveCost
{
    public function __invoke(Cost $cost, ?User $by = null): void
    {
        $car = $cost->car;
        $cost->delete();
        $car->log($by, ['do' => 'cost_removed', 'title' => $cost->title, 'amount' => $cost->amount]);
        Car::resyncHolder($car->fresh(), $by);
        GarageChanged::dispatch($car);
        // Ход в чате (03.12.2026, `ManagerSays`).
        \App\Chats\ManagerSays::garage($car, $by, 'Расход убран: '.mb_strtolower((string) $cost->title).' '.\App\Support\Money::rub((float) $cost->amount));
    }
}
