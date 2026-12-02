<?php

namespace App\Billing\Bank\Console;

use App\Billing\Acquiring\SbpLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Выписка, пока ждут оплату по QR-наклейке (03.12.2026): раз в минуту, а пока на QR смотрят (`SbpLink::WATCH`) — раз в 5 с
 * до конца минуты одним процессом. Планировщик пускает её первой в минуте (`routes/console.php`): сам он повторы «раз в
 * 5 с» начинает только после задач минуты на переднем плане, и выписка вставала на 15–20 с. Метка погасла — выходим.
 */
final class WatchSbp extends Command
{
    /** Цикл идёт: запасной 5-секундный `bank:sync` планировщика (на минуту, где «Оплатить» нажали посреди) не нужен. */
    public const RUNNING = 'bank:watch:running';

    protected $signature = 'bank:watch';

    protected $description = 'Выписка Сбера раз в 5 с, пока плательщик смотрит на QR наклейки';

    public function handle(): int
    {
        $until = now()->addSeconds(54);
        Cache::put(self::RUNNING, true, 90);
        try {
            do {
                $started = microtime(true);
                $this->callSilently('bank:sync');
                if (! Cache::has(SbpLink::WATCH)) {
                    break;
                }
                $rest = 5 - (microtime(true) - $started);
                if ($rest > 0) {
                    usleep((int) ($rest * 1_000_000));
                }
            } while (now()->lt($until));
        } finally {
            Cache::forget(self::RUNNING);
        }

        return self::SUCCESS;
    }
}
