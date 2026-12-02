<?php

namespace App\Billing\Receipts\Console;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Receipts\Receipt;
use App\Telegram\Jobs\NotifyOwner;
use App\Telegram\Messages\ReceiptState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Сторож чеков (03.12.2026, владелец: «чеки — кот в мешке»): оплата прошла, а чек за полчаса так и не пробит — владельцу в
 * Telegram, по каждому один раз. Документ кассы Эвотор висит «new»/«wait» (касса не ответила); попытка оплачена, а чека нет —
 * ЮKassa держит «pending» или касса не подключена и документа нет вовсе. Исход потом придёт сам (`ReceiptState` «пробит»).
 */
final class WatchReceipts extends Command
{
    protected $signature = 'receipts:watch';

    protected $description = 'Пишет владельцу о чеках, не пробитых за 30 минут';

    public function handle(): int
    {
        $window = fn ($q) => $q->where('created_at', '<', now()->subMinutes(30))->where('created_at', '>', now()->subDays(3));
        $late = 0;
        foreach (Receipt::whereIn('status', ['new', 'wait'])->where($window)->get() as $receipt) {
            $late += $this->tell('r'.$receipt->id, new ReceiptState($receipt, 'late'));
        }
        $attempts = AcquiringPayment::where('status', 'succeeded')->where($window)
            ->where(fn ($q) => $q->whereNull('receipt_status')->orWhere('receipt_status', 'pending'))
            ->whereNotIn('id', Receipt::whereNotNull('attempt_id')->select('attempt_id'))->with('link.invoice')->get();
        foreach ($attempts as $attempt) {
            $late += $this->tell('a'.$attempt->id, new ReceiptState($attempt, 'late'));
        }
        $this->info('Не пробито за 30 минут, новых: '.$late);

        return self::SUCCESS;
    }

    private function tell(string $key, ReceiptState $message): int
    {
        if (! Cache::add('receipt-late:'.$key, 1, now()->addDays(7))) {
            return 0;
        }
        NotifyOwner::dispatch($message);

        return 1;
    }
}
