<?php

namespace App\Tasks;

use App\Support\StaffCache;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * Число у логотипа CRM, в таб-баре и на иконке XCAR Tasks (13.12.2026, владелец: «только просрочено и сегодня»): открытые не тихие
 * задачи человека со сроком до конца дня; `late` — из них просроченные (капсула красная). Лёгкий запрос по `task_user` на каждую
 * страницу CRM, кэш полминуты на человека; `Sync` сбрасывает его тронутым людям.
 */
final class Counts
{
    /** @return array{now: int, late: int} */
    public static function of(User|int $user): array
    {
        $id = $user instanceof User ? $user->id : $user;

        return StaffCache::remember(self::key($id), 30, function () use ($id) {
            $end = now()->setTimezone('Europe/Moscow')->endOfDay()->setTimezone(config('app.timezone'));
            $row = DB::table('tasks')->join('task_user', 'task_user.task_id', '=', 'tasks.id')->where('task_user.user_id', $id)
                ->whereNull('tasks.done_at')->where('tasks.quiet', false)->whereNotNull('tasks.due_at')
                ->selectRaw('count(*) filter (where tasks.due_at <= ?) as now, count(*) filter (where tasks.due_at < ?) as late', [$end, now()])
                ->first();

            return ['now' => (int) ($row->now ?? 0), 'late' => (int) ($row->late ?? 0)];
        }, null);
    }

    /**
     * Свои задачи по вкладкам колеса «Предложений» — красные числа колеса глазами человека (`Responsibility::wheel`, 13.12.2026):
     * дело сделки — вкладка его машины в раскладке, вывоз, гараж и пачки — своя вкладка (`Kind::tab`); тихие не считаются, пачка —
     * своим числом. @return array<string, int>
     */
    public static function byTab(User|int $user): array
    {
        $id = $user instanceof User ? $user->id : $user;

        return StaffCache::remember(self::key($id).':tabs', 30, function () use ($id) {
            $rows = DB::table('tasks')->join('task_user', 'task_user.task_id', '=', 'tasks.id')->where('task_user.user_id', $id)
                ->whereNull('tasks.done_at')->where('tasks.quiet', false)->where('tasks.kind', '!=', Kind::Manager->value)
                ->leftJoin('offer_tab_index as i', fn ($j) => $j->on('i.offer_id', '=', 'tasks.offer_id')->where('i.kind', 'deal'))
                ->get(['tasks.kind', 'tasks.count', 'i.tab']);
            $out = [];
            foreach ($rows as $r) {
                $kind = Kind::tryFrom($r->kind);
                $tab = $kind?->tab() ?? $r->tab;
                if ($tab) {
                    $out[$tab] = ($out[$tab] ?? 0) + ($kind?->batch() ? max(1, (int) $r->count) : 1);
                }
            }

            return $out;
        }, null);
    }

    /** Подпись счётчика задач для экранного диктора (`x-task.capsule`). */
    public static function words(int $now, int $late): string
    {
        if ($now === 0) {
            return 'Задачи, на сегодня всё сделано';
        }

        return 'Задачи, на сегодня '.$now.($late > 0 ? ', из них просрочено '.$late : '');
    }

    /** @param list<int> $userIds */
    public static function forget(array $userIds): void
    {
        foreach ($userIds as $id) {
            StaffCache::forget(self::key((int) $id));
            StaffCache::forget(self::key((int) $id).':tabs');
        }
    }

    private static function key(int $id): string
    {
        return 'tasks:counts:'.$id;
    }
}
