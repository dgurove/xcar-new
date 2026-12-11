<?php

namespace App\Billing\Acquiring\Console;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Actions\SettleAcquiring;
use App\Billing\Acquiring\Actions\SettleRefund;
use App\Billing\Acquiring\Gateways;
use App\Billing\Acquiring\SberQr;
use App\Billing\Receipts\Actions\Fiscalize;
use App\Billing\Receipts\Evotor;
use App\Billing\Receipts\Receipt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Подстраховка уведомлений: всё незавершённое перечитывается у провайдера — уведомление потерялось или сервер лежал,
 * оплата всё равно ляжет в счёт в пределах пяти минут. Отменой попытку помечает только ответ провайдера, не возраст:
 * брошенные ЮKassa отменяет сама за час-другой, и список не растёт; протухший QR Сбера отзываем сами (`SberQr::revoke`). Старше суток — раз в час, чтобы не долбить API.
 * Заодно дочитываются чек успешных (пока не пробит, трое суток), возвраты «в обработке» и чеки кассы Эвотор по Сберу
 * (не ушли или ждут — трое суток).
 */
final class SyncAcquiring extends Command
{
    protected $signature = 'acquiring:sync';

    protected $description = 'Сверяет незавершённые оплаты по ссылкам с ЮKassa и Сбером';

    public function handle(Gateways $gateways, SberQr $sber, SettleAcquiring $settle, SettleRefund $refund, Fiscalize $fiscalize, Evotor $kassa): int
    {
        $providers = array_map(fn ($g) => $g->name(), $gateways->configured());
        if (! $providers) {
            return self::SUCCESS;
        }
        $due = fn ($q) => $q->where('created_at', '>', now()->subDay())->orWhereNull('checked_at')->orWhere('checked_at', '<', now()->subHour());
        $open = AcquiringPayment::whereIn('provider', $providers)->whereIn('status', ['pending', 'waiting_for_capture'])->where($due)->orderBy('id')->get();
        // Чек провайдера со своими чеками — его статус платежа; чек кассы Эвотор (Сбер, ЮKassa с 04.12.2026) — документ кассы, ниже.
        $own = array_map(fn ($g) => $g->name(), array_filter($gateways->configured(), fn ($g) => $g->receipts()));
        $receipts = AcquiringPayment::whereIn('provider', $own)->where('status', 'succeeded')->where('receipt_status', 'pending')->where('created_at', '>', now()->subDays(3))->orderBy('id')->get();
        foreach ($open->concat($receipts) as $attempt) {
            try {
                $attempt = $settle($attempt);
                // Сначала статус: оплаченный заказ отзыв бы отклонил и задержал зачисление.
                if ($attempt->provider === $sber->name() && $attempt->isPending() && $attempt->created_at->lt(now()->subMinutes($sber->freshMinutes() + 10))) {
                    $sber->revoke($attempt->external_id);
                    $settle($attempt);
                }
            } catch (Throwable $e) {
                Log::warning('acquiring: '.$attempt->external_id.' — '.$e->getMessage());
            }
        }
        foreach (AcquiringPayment::whereIn('provider', $providers)->where('refund_status', 'pending')->whereNotNull('refund_id')->get() as $attempt) {
            try {
                $refund($gateways->for($attempt)->fetchRefund($attempt->refund_id));
            } catch (Throwable $e) {
                Log::warning('acquiring: возврат '.$attempt->refund_id.' — '.$e->getMessage());
            }
        }
        foreach ($kassa->configured() ? Receipt::whereIn('status', ['new', 'wait'])->where('created_at', '>', now()->subDays(3))->orderBy('id')->get() : [] as $receipt) {
            try {
                $fiscalize->check($receipt);
            } catch (Throwable $e) {
                Log::warning('acquiring: чек '.$receipt->external_id.' — '.$e->getMessage());
            }
        }
        $this->info('Проверено: '.$open->count().', чеков: '.$receipts->count());

        return self::SUCCESS;
    }
}
