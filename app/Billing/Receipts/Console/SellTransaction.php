<?php

namespace App\Billing\Receipts\Console;

use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use App\Billing\Receipts\Actions\Fiscalize;
use Illuminate\Console\Command;

/**
 * Чек кассой Эвотор по строке выписки без счёта (01.12.2026: проверочные 10 ₽ по наклейке; так же — оплата по наклейке на
 * месте): приход на сумму плательщика (с комиссией Сбера), строка выписки — «скрыта» с пометкой, что чек пробит.
 */
final class SellTransaction extends Command
{
    protected $signature = 'receipts:sell-tx {id : строка выписки} {--title=Услуги подбора : позиция чека} {--email= : куда чек, иначе наша почта}';

    protected $description = 'Пробивает чек Эвотора по строке выписки без счёта';

    public function handle(Fiscalize $fiscalize): int
    {
        $tx = Transaction::findOrFail($this->argument('id'));
        if (! $tx->isIncoming() || $tx->state === Transaction::MATCHED) {
            $this->error('Строка не входящая или уже привязана к счёту — чек по оплате счёта пробивается сам');

            return self::FAILURE;
        }
        $receipt = $fiscalize->sellTransaction($tx, (string) $this->option('title'), (string) ($this->option('email') ?: config('xcar.company.email')));
        if (! $receipt) {
            $this->error('Касса Эвотор не подключена');

            return self::FAILURE;
        }
        $tx->update(['state' => Transaction::IGNORED, 'note' => 'Без счёта, чек на '.SbpLink::gross($tx).' ₽ пробит', 'decided_at' => now()]);
        $this->info('Чек '.$receipt->external_id.': '.$receipt->status.($receipt->error ? ' — '.$receipt->error : ''));

        return self::SUCCESS;
    }
}
