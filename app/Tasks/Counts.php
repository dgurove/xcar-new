<?php

namespace App\Tasks;

use App\Support\StaffCache;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * Число у логотипа CRM, в таб-баре и на иконке XCAR Tasks (13.12.2026, владелец: «только просрочено и сегодня»): открытые не тихие
 * задачи человека со сроком до конца дня; `late` — из них просроченные (капсула красная); `all` — все открытые не тихие: шапка CRM
 * с 16.12.2026 — «! просрочено | ☰ всего» (владелец выбрал вариант А: «99+ горящих, а всего 1 — никто не понимает», серое было
 * «на сегодня без просроченных»). Лёгкий запрос по `task_user` на каждую
 * страницу CRM, кэш полминуты на человека; `Sync` сбрасывает его тронутым людям.
 * Главному администратору (`Role::Owner`) своих задач не дают (`Owners::fallback`, «Разобрать письма»), и у него всегда была галочка —
 * ему число всех задач админов и модераторов, без повторов задачи на двоих (16.12.2026, владелец: «отображай все задачи админов и модеров»).
 */
final class Counts
{
    /** now — со сроком до конца дня (значок приложения), late — просрочено, all — все открытые не тихие (шапка CRM). @return array{now: int, late: int, all: int} */
    public static function of(User|int $user): array
    {
        $id = $user instanceof User ? $user->id : $user;

        return StaffCache::remember(self::key($id), 30, function () use ($id) {
            $end = now()->setTimezone('Europe/Moscow')->endOfDay()->setTimezone(config('app.timezone'));
            $team = in_array($id, self::ownerIds(), true);
            $row = DB::table('tasks')->join('task_user', 'task_user.task_id', '=', 'tasks.id')
                ->when($team, fn ($q) => $q->whereIn('task_user.user_id', Owners::staffIds()), fn ($q) => $q->where('task_user.user_id', $id))
                ->whereNull('tasks.done_at')->where('tasks.quiet', false)->where(Task::awake(...))
                ->selectRaw('count(distinct tasks.id) filter (where tasks.due_at <= ?) as now, count(distinct tasks.id) filter (where tasks.due_at < ?) as late, count(distinct tasks.id) as total', [$end, now()])
                ->first();

            return ['now' => (int) ($row->now ?? 0), 'late' => (int) ($row->late ?? 0), 'all' => (int) ($row->total ?? 0)];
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
                ->whereNull('tasks.done_at')->where('tasks.quiet', false)->where(Task::awake(...))->where('tasks.kind', '!=', Kind::Manager->value)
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
    public static function words(int $all, int $late): string
    {
        if ($all === 0) {
            return 'Задачи, всё сделано';
        }

        return 'Задачи, всего '.$all.($late > 0 ? ', из них просрочено '.$late : '');
    }

    /** @param list<int> $userIds */
    public static function forget(array $userIds): void
    {
        foreach ($userIds as $id) {
            StaffCache::forget(self::key((int) $id));
            StaffCache::forget(self::key((int) $id).':tabs');
        }
    }

    /** Главные администраторы: им число команды (`of`), и сброс их числа вместе с любым сотрудником (`Sync::touched`). @return list<int> */
    public static function ownerIds(): array
    {
        return once(fn () => User::withRole(Role::Owner)->whereNull('rejected_at')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    private static function key(int $id): string
    {
        return 'tasks:counts:v2:'.$id;
    }
}
