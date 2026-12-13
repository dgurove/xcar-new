<?php

namespace App\Tasks;

use App\Users\User;
use App\Workflow\Stage;
use App\Workflow\WaitsFor;

/**
 * Что за этап маршрута — словами (13.12.2026, владелец: «каждый этап — либо ожидание, либо задача менеджера, либо задача сотрудника»):
 * «Ожидание: поставщик», «Задача менеджера», «Задача: Алина» (исполнитель этапа, иначе — по виду дела), «Конец».
 */
final class StageType
{
    public static function of(Stage $stage): string
    {
        return match ($stage->waits_for) {
            WaitsFor::Supplier => 'Ожидание: поставщик',
            WaitsFor::Manager => 'Задача менеджера',
            WaitsFor::Nobody => 'Конец',
            WaitsFor::Us => 'Задача'.(($names = self::performers($stage)) ? ': '.$names : ' сотрудника'),
        };
    }

    private static function performers(Stage $stage): ?string
    {
        $ids = array_filter((array) ($stage->performer_ids ?? []));

        return $ids ? User::whereIn('id', $ids)->get()->map(fn (User $u) => $u->firstName())->implode(', ') : null;
    }
}
