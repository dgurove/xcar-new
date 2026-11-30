<?php

namespace App\Billing\Console;

use App\Billing\StorageDays;
use App\Park\Vehicle;
use Illuminate\Console\Command;

/**
 * Сутки хранения (`StorageDays`): ночью — новые сутки стоящим ТС и пересборка всех (сторож: прайс «на сегодня» для дней без
 * прайса, правки мимо событий модели). `--backfill` — первое заполнение заново: сутки, прежние счета, «выставлено по».
 */
class StorageDaysCommand extends Command
{
    protected $signature = 'park:storage-days {--backfill}';

    protected $description = 'Сутки хранения: дописать и пересобрать';

    public function handle(): int
    {
        if ($this->option('backfill')) {
            $this->info(json_encode(StorageDays::backfill(), JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        $n = 0;
        Vehicle::withoutGlobalScopes()->whereNotNull('accepted_at')->orderBy('id')->chunkById(100, function ($vehicles) use (&$n) {
            foreach ($vehicles as $v) {
                StorageDays::rebuild($v);
                $n++;
            }
        });
        $this->info("ТС: {$n}");

        return self::SUCCESS;
    }
}
