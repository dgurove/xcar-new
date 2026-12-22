<?php

namespace App\Tasks\Actions;

use App\Offers\OfferEventType;
use App\Support\Ago;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\User;
use Illuminate\Support\Carbon;

/**
 * «Отложить…» (22.12.2026, владелец: дело сейчас сделать нельзя — машина в залоге, поставщик на паузе, ждём звонка, — а задача висит
 * красной): до срока её нет ни в счётчиках, ни в просрочке, ни в своей стопке — она в «Отложено» с причиной. В срок возвращается сама
 * (`Task::due` — на этот день). Дело сменилось — это другая задача (другой ключ), и она не отложена. `until` null — вернуть сейчас.
 */
final class SnoozeTask
{
    public function __invoke(Task $task, User $by, ?Carbon $until, ?string $why = null): void
    {
        $task->forceFill(['snoozed_until' => $until, 'snooze_why' => $until ? $why : null, 'snoozed_by' => $until ? $by->id : null,
            // Вернётся к сроку — о просрочке можно сказать снова.
            'overdue_sent_at' => $until ? null : $task->overdue_sent_at])->save();
        $task->offer?->log(OfferEventType::Note, $by, ['text' => $until
            ? 'Задача «'.$task->title.'» отложена до '.Ago::at($until, words: false).': '.$why
            : 'Задача «'.$task->title.'» возвращена']);
        Sync::touched($task->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * Срок из выбора шторки: завтра, через 3 дня, через неделю — к 9:00 по Москве; своя дата — тем же часом.
     *
     * @param  array{when: string, until?: ?string}  $data
     */
    public static function until(array $data): Carbon
    {
        $day = match ($data['when']) {
            'd1' => now('Europe/Moscow')->addDay(),
            'd3' => now('Europe/Moscow')->addDays(3),
            'd7' => now('Europe/Moscow')->addWeek(),
            default => Carbon::parse($data['until'], 'Europe/Moscow'),
        };

        return $day->setTime(9, 0)->setTimezone(config('app.timezone'));
    }
}
