<?php

namespace App\Tasks\Actions;

use App\Notifications\TaskNotice;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Tasks\Due;
use App\Tasks\Kind;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * «Поручить» (13.12.2026): задача руками — что сделать, кому (одному или нескольким: «кто первый сделает, тот и молодец»), срок (по
 * умолчанию сегодня к 19:00, после 17:00 — завтра к 12:00), машина — если поручили из её окна. Исполнителям — пуш.
 */
final class CreateTask
{
    /** @param list<int> $userIds */
    public function __invoke(User $by, string $title, array $userIds, ?Carbon $due = null, ?string $note = null, ?Offer $offer = null): Task
    {
        $deal = $offer ? Deal::active()->where('offer_id', $offer->id)->first() : null;
        $task = Task::create([
            'key' => 'manual:'.Str::uuid(),
            'kind' => Kind::Manual,
            'origin' => Task::MANUAL,
            'offer_id' => $offer?->id,
            'deal_id' => $deal?->id,
            'title' => mb_substr(trim($title), 0, 240),
            'note' => $note ? trim($note) : null,
            'since' => now(),
            'due_at' => $due ?? Due::manual(),
            'author_id' => $by->id,
        ]);
        $task->users()->sync($userIds);
        $offer?->log(OfferEventType::Note, $by, ['text' => 'Поручение «'.$task->title.'», делает '.User::whereIn('id', $userIds)->pluck('name')->implode(', ')]);
        Sync::touched(array_values(array_unique([...$userIds, $by->id])));
        $to = User::whereIn('id', $userIds)->where('id', '!=', $by->id)->get();
        if ($to->isNotEmpty() && ! Sync::$silent) {
            \Illuminate\Support\Facades\Notification::send($to, new TaskNotice($task->id, TaskNotice::ASSIGNED, $task->title, Sync::carLine($task), $by, $task->note));
        }

        return $task;
    }
}
