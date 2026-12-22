<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Tasks\Sync;
use App\Tasks\Task;
use Illuminate\Support\Facades\Notification;

/**
 * Срок задачи вышел — один пуш исполнителям (13.12.2026, владелец: «срок вышел — один раз»), `overdue_sent_at`. Тихие и дела
 * менеджеров — нет: у менеджера просрочка горит красным в его задачах, напоминания шагов у него свои.
 */
final class TickTasks
{
    public function __invoke(): int
    {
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
}
