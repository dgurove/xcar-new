<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\User;

/** «Готово» у поручения — любой исполнитель (или автор). Автору — строкой в ленте, без пуша. */
final class FinishTask
{
    public function __invoke(Task $task, User $by): void
    {
        $task->forceFill(['done_at' => now(), 'done_by' => $by->id, 'outcome' => Task::DONE])->save();
        $users = $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        Sync::touched(array_values(array_unique([...$users, (int) $task->author_id])));
        if ($task->author && $task->author_id !== $by->id && ! Sync::$silent) {
            $task->author->notify(new TaskNotice($task->id, TaskNotice::DONE, $task->title, Sync::carLine($task), $by));
        }
    }
}
