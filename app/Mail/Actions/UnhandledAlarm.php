<?php

namespace App\Mail\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Mail\Unhandled;
use App\Mail\UnhandledRow;
use App\Notifications\UnhandledMailNotice;
use App\Telegram\Messages\UnhandledMail;
use App\Users\Role;
use App\Users\User;
use Illuminate\Support\Facades\Cache;

/**
 * Шаг `offers:tick` (30.12.2026, владелец: «выносить мозг, пока срочно не заведём», «только давай только Дмитрию Гурову»): письма без ТС
 * (`Unhandled`) — пушем и в Telegram сразу, как появилось новое, и дальше каждый час одним сообщением на все. С 9 до 21 по Москве;
 * пришедшее ночью — в 9:00. Состав или запор окна сменился — шапка и окно у владельца перечитываются.
 */
final class UnhandledAlarm
{
    private const TOLD = 'mail:unhandled-told';

    private const SHOWN = 'mail:unhandled-shown';

    /** Строк в сообщении; остальное — числом в заголовке. */
    private const LINES = 5;

    public function __invoke(): int
    {
        $items = Unhandled::collect();
        $owners = User::withRole(Role::Owner)->whereNull('rejected_at')->get();
        $shown = Unhandled::state($items).Unhandled::print($items);
        if (Cache::get(self::SHOWN) !== $shown) {
            Cache::forever(self::SHOWN, $shown);
            \App\Support\StaffCache::bump(\App\Support\StaffCache::COUNTS);
            app(Publisher::class)->badges($owners->map(fn (User $u) => Topics::user($u))->all());
        }
        if (! $items) {
            Cache::forget(self::TOLD);

            return 0;
        }
        $hour = (int) now('Europe/Moscow')->format('G');
        $told = Cache::get(self::TOLD);
        $keys = array_map(fn (array $i) => $i['kind'].$i['id'], $items);
        if ($hour < 9 || $hour >= 21 || ($told && ! array_diff($keys, $told['keys']) && now()->getTimestamp() - $told['at'] < 3570)) {
            return 0;
        }
        Cache::forever(self::TOLD, ['at' => now()->getTimestamp(), 'keys' => $keys]);
        // Новое — первым: старое в сообщении уже видели.
        $fresh = array_values(array_filter($items, fn (array $i) => ! in_array($i['kind'].$i['id'], $told['keys'] ?? [], true)));
        $rest = array_values(array_filter($items, fn (array $i) => ! in_array($i, $fresh, true)));
        $lines = UnhandledRow::of(array_slice([...$fresh, ...$rest], 0, self::LINES))->map(fn (UnhandledRow $r) => $r->line())->all();
        foreach ($owners as $owner) {
            $notice = new UnhandledMailNotice(count($items), $lines);
            $owner->notify($notice->withTelegram(new UnhandledMail($notice->title(), $lines)));
        }

        return count($items);
    }
}
