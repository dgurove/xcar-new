<?php

namespace App\Billing\Registry\Console;

use App\Billing\Registry\DailyRegistry;
use App\Billing\Registry\SendRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Утром — реестр платежей и возвратов по ссылкам за вчера бухгалтеру (`DailyRegistry`, 02.12.2026). Пустой день — без
 * письма. `--dry` — только собрать файл (путь в выводе), `--to` — другим адресам (проверка), `--date` — за другой день.
 */
final class RegistryCommand extends Command
{
    protected $signature = 'billing:registry {--date= : день, по умолчанию вчера} {--to= : адреса через запятую вместо бухгалтера} {--dry : только файл, без письма}';

    protected $description = 'Шлёт бухгалтеру реестр платежей и возвратов по ссылкам за день';

    public function handle(SendRegistry $send): int
    {
        $registry = new DailyRegistry($this->option('date') ? Carbon::parse($this->option('date')) : now()->subDay());
        $totals = $registry->totals()['Всего'];
        $this->info($registry->day->format('d.m.Y').': платежей '.$totals['count'].' на '.DailyRegistry::money($totals['sum']).', возвратов '.$registry->refunds->count());
        if ($this->option('dry')) {
            $path = storage_path('app/'.$registry->filename());
            file_put_contents($path, $registry->xlsx());
            $this->line($path);

            return self::SUCCESS;
        }
        if ($registry->isEmpty()) {
            return self::SUCCESS;
        }
        if (! config('xcar.registry.enabled') && ! $this->option('to')) {
            $this->warn('Реестр выключен (REGISTRY=false): письмо не ушло');

            return self::SUCCESS;
        }
        $send($registry, $this->option('to') ? array_map('trim', explode(',', (string) $this->option('to'))) : null);

        return self::SUCCESS;
    }
}
