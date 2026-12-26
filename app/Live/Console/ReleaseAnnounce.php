<?php

namespace App\Live\Console;

use App\Live\Publisher;
use Illuminate\Console\Command;

/**
 * «Обновляемся» всем открытым окнам — зовёт `deploy/deploy.sh` за пару секунд до замены контейнера сайта (18.11.2026,
 * владелец: «каждый раз, когда деплою, им кажется, что сервер упал»). Окно показывает заставку и само её убирает, когда
 * сайт снова отвечает (`resources/js/lib/updating.js`).
 */
final class ReleaseAnnounce extends Command
{
    protected $signature = 'release:announce';

    protected $description = 'Сказать открытым окнам, что идёт выкладка';

    public function handle(Publisher $publish): int
    {
        // Время объявления: телефон, спавший во время выкладки, получит событие из истории хаба позже — и должен понять, что оно
        // старое (26.12.2026, Армен: заставка на минуту через 14 минут после выкладки).
        $publish->everyone('release', ['at' => now()->getTimestampMs()]);

        return self::SUCCESS;
    }
}
