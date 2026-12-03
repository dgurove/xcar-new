<?php

namespace App\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Уведомления, упавшие за время выкладки, — снова в очередь (03.12.2026, владелец: «чтобы уведомление не терялось из-за
 * выкладки»). Задание, поставленное старым кодом, новый может не прочитать; тревога о нём приходит (`deploy/check.sh`), а
 * само оно не повторялось. `deploy.sh` зовёт команду после `up` с временем начала выкладки. Повторяется задание одного
 * канала одного человека: строка ленты и Telegram не задваиваются.
 */
final class RetryFailedNotices extends Command
{
    protected $signature = 'notices:retry-since {since : время начала, @unix или дата}';

    protected $description = 'Возвращает в очередь уведомления, упавшие с указанного времени';

    public function handle(): int
    {
        $raw = (string) $this->argument('since');
        $since = str_starts_with($raw, '@') ? Carbon::createFromTimestamp((int) substr($raw, 1), config('app.timezone')) : Carbon::parse($raw);
        $ids = DB::table('failed_jobs')->where('failed_at', '>=', $since)->get(['uuid', 'payload'])
            ->filter(fn ($f) => str_starts_with((string) (json_decode($f->payload, true)['displayName'] ?? ''), 'App\\Notifications\\'))
            ->pluck('uuid')->all();
        if ($ids) {
            Artisan::call('queue:retry', ['id' => $ids]);
        }
        $this->line('уведомлений снова в очереди: '.count($ids));

        return self::SUCCESS;
    }
}
