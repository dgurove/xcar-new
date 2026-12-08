<?php

namespace App\Garage\Console;

use App\Garage\Car;
use App\Garage\CarState;
use App\Users\User;
use Illuminate\Console\Command;

/**
 * Гаражные на «Вывозе», а машину уже не везут (08.12.2026, Geely 456988/2026: под себя завели, когда она полгода стояла у
 * нас, — «ТС ещё не забрали»): на «Подготовку» (`Car::arrived`, `Car::startPrep`). Без `--apply` — только список.
 */
final class UnstickCommand extends Command
{
    protected $signature = 'garage:unstick {--apply} {--by= : кто переносит (id сотрудника), для «Истории»}';

    protected $description = 'Гаражные на «Вывозе», что уже у нас или привезены, — на подготовку';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $by = User::find($this->option('by'));
        if ($apply && ! $by) {
            $this->error('--by=<id сотрудника>');

            return self::FAILURE;
        }
        $cars = Car::where('state', CarState::Waiting)->with(['offer.parkVehicle', 'offer.car', 'manager'])->orderBy('id')->get();
        $n = 0;
        foreach ($cars as $car) {
            if (! $car->arrived()) {
                continue;
            }
            $n++;
            $this->line(($car->offer->claim_ref ?? $car->offer->number).' '.$car->offer->title().' | '.($car->manager?->shortName() ?? 'под себя')
                .' | '.$car->offer->car_place?->label().($apply ? ' → подготовка' : ''));
            if ($apply) {
                $car->startPrep($by);
            }
        }
        $this->info(($apply ? 'Перенесено: ' : 'Перенесу: ').$n);

        return self::SUCCESS;
    }
}
