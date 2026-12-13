<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\User;
use Illuminate\Support\Facades\Notification;

/** «Отменить» поручение — автор или админ. Исполнителям — строкой в ленте, без пуша. */
final class CancelTask
{
    public function __invoke(Task $task, User $by): void
    {
        $task->forceFill(['done_at' => now(), 'done_by' => $by->id, 'outcome' => Task::CANCELLED])->save();
        $users = $task->users()->get();
        Sync::touched(array_values(array_unique([...$users->pluck('id')->map(fn ($id) => (int) $id)->all(), (int) $task->author_id])));
        $to = $users->reject(fn (User $u) => $u->id === $by->id);
        if ($to->isNotEmpty() && ! Sync::$silent) {
            Notification::send($to, new TaskNotice($task->id, TaskNotice::CANCELLED, $task->title, Sync::carLine($task), $by));
        }
    }
}
