<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Tasks\TaskPin;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * «Передать…» (13.12.2026): задача остаётся у новых исполнителей до выполнения — раскладка её больше не трогает (`passed_at`), следующие
 * по машине идут по раскладке. «И следующие по этой машине» — машина за ними до конца сделки (`TaskPin`). Новым — пуш, в «Истории»
 * машины — строка, кто кому передал.
 */
final class PassTask
{
    /** @param list<int> $userIds */
    public function __invoke(Task $task, User $by, array $userIds, ?string $note = null, bool $pin = false): void
    {
        $was = $task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        DB::transaction(function () use ($task, $by, $userIds, $note, $pin) {
            $task->users()->sync($userIds);
            $task->forceFill(['passed_at' => now(), 'passed_by' => $by->id, 'note' => $note ?: $task->note])->save();
            if ($pin && $task->offer_id) {
                $deal = Deal::active()->where('offer_id', $task->offer_id)->first();
                TaskPin::updateOrCreate(['offer_id' => $task->offer_id], ['deal_id' => $deal?->id, 'user_ids' => $userIds, 'author_id' => $by->id]);
            }
        });
        $to = User::whereIn('id', $userIds)->get();
        $task->offer?->log(OfferEventType::Note, $by, ['text' => 'Задача «'.$task->title.'» передана, делает '.$to->pluck('name')->implode(', ')
            .($pin ? ', и следующие по машине' : '').($note ? '. '.$note : '')]);
        Sync::touched(array_values(array_unique([...$was, ...$userIds])));
        $new = $to->reject(fn (User $u) => $u->id === $by->id || in_array($u->id, $was, true));
        if ($new->isNotEmpty() && ! Sync::$silent) {
            Notification::send($new, new TaskNotice($task->id, TaskNotice::PASSED, $task->title, Sync::carLine($task), $by, $note));
        }
    }
}
