<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Tasks\Kind;
use App\Tasks\Sync;
use App\Tasks\Task;
use Illuminate\Support\Facades\Notification;

/**
 * Срок задачи вышел — один пуш исполнителям (13.12.2026, владелец: «срок вышел — один раз»), `overdue_sent_at`. Тихие и дела
 * менеджеров — нет: у менеджера просрочка горит красным в его задачах, напоминания шагов у него свои.
 *
 * Два дела напоминают каждое утро в 10:00, пока не сделаны (24.12.2026, Z691/046/10462/26: два уведомления Андрей не открыл, и Альфе
 * не писали четыре дня): «Принять по нашей цене» и первое письмо поставщику «Проявить интерес».
 */
final class TickTasks
{
    /** Час утреннего напоминания, по Москве. */
    private const MORNING = 10;

    public function __invoke(): int
    {
        $this->remind();
        $late = Task::open()->staff()->awake()->where('quiet', false)->whereNull('overdue_sent_at')->where('due_at', '<', now())
            ->with('users')->orderBy('due_at')->limit(100)->get();
        foreach ($late as $task) {
            $task->forceFill(['overdue_sent_at' => now()])->save();
            if ($task->users->isNotEmpty()) {
                Notification::send($task->users, new TaskNotice($task->id, TaskNotice::OVERDUE, $task->title, Sync::carLine($task)));
            }
        }
        // Задача перешла в «Просрочено» — капсула красная: числа людей заново.
        $late->isNotEmpty() && Sync::touched($late->flatMap(fn (Task $t) => $t->users->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all());

        return $late->count();
    }

    private function remind(): void
    {
        $now = now('Europe/Moscow');
        if ($now->hour < self::MORNING) {
            return;
        }
        // Сегодня уже говорили — завтра.
        $tasks = Task::open()->staff()->awake()->where('quiet', false)->where('due_at', '<', now())
            ->where('overdue_sent_at', '<', $now->copy()->startOfDay()->setTimezone(config('app.timezone')))
            ->where(fn ($q) => $q->where('kind', Kind::AcceptAgreed->value)->orWhere('key', 'like', 'deal:%:letter-agree:interest'))
            ->with('users')->orderBy('due_at')->limit(100)->get();
        foreach ($tasks as $task) {
            $task->forceFill(['overdue_sent_at' => now()])->save();
            if ($task->users->isNotEmpty()) {
                Notification::send($task->users, new TaskNotice($task->id, TaskNotice::WAITING, $task->title, Sync::carLine($task)));
            }
        }
    }
}
