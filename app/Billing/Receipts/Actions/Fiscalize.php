<?php

namespace App\Billing\Receipts\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Events\OnlinePaymentTrouble;
use App\Billing\Receipts\Evotor;
use App\Billing\Receipts\Receipt;
use App\Billing\Vat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Чек 54-ФЗ кассой Эвотор по оплате через Сбер — тем же видом, что бьёт ЮKassa (`YooKassa::receipt`): одна позиция, услуга,
 * полный расчёт, НДС ставкой счёта, чек — на почту плательщика. Приход — после оплаты (`SettleAcquiring`), возврат прихода —
 * после возврата (`RefundAcquiring`). Документ заводится строкой до запроса, `external_id` — от попытки и операции: сбой между
 * кассой и нами повторяет тот же документ, второго чека не будет. Итог кассы дочитывает `check` (`acquiring:sync`).
 * Статус прихода — в `receipt_status` попытки словами ЮKassa: pending / succeeded / canceled; не пробился — `OnlinePaymentTrouble`.
 */
final class Fiscalize
{
    public function __construct(private Evotor $kassa) {}

    public function sell(AcquiringPayment $attempt): Receipt
    {
        $attempt->update(['receipt_status' => 'pending']);

        return $this->issue($attempt, Receipt::SELL, $attempt->amount, 'xcar-'.$attempt->id.'-sell');
    }

    public function refund(AcquiringPayment $attempt, float $amount): Receipt
    {
        return $this->issue($attempt, Receipt::REFUND, $amount, 'xcar-'.$attempt->id.'-refund-'.(int) round($attempt->refunded * 100));
    }

    /** Итог кассы по ждущему документу; «new» (запрос не ушёл) — отправить снова. */
    public function check(Receipt $receipt): Receipt
    {
        if ($receipt->status === 'new' || ! $receipt->uuid) {
            return $this->send($receipt);
        }
        $r = $this->kassa->report($receipt->uuid);

        return $this->settle($receipt, $r['status'], $r['error'], $r['payload']);
    }

    private function issue(AcquiringPayment $attempt, string $operation, float $amount, string $external): Receipt
    {
        $receipt = Receipt::firstOrCreate(['external_id' => $external], ['attempt_id' => $attempt->id, 'operation' => $operation, 'amount' => round($amount, 2), 'status' => 'new']);

        return $receipt->status === 'new' ? $this->send($receipt) : $receipt;
    }

    private function send(Receipt $receipt): Receipt
    {
        try {
            $r = $this->kassa->register($receipt->operation, $this->body($receipt));
        } catch (Throwable $e) {
            // Касса не ответила — документ остаётся «new», `acquiring:sync` отправит его снова тем же `external_id`.
            $receipt->update(['error' => Str::limit($e->getMessage(), 250, '')]);

            return $receipt;
        }
        $receipt->update(['uuid' => $r['uuid'] ?? $receipt->uuid]);

        return $this->settle($receipt, $r['status'], $r['error']);
    }

    private function settle(Receipt $receipt, string $status, ?string $error, ?array $payload = null): Receipt
    {
        $was = $receipt->status;
        $receipt->update(['status' => in_array($status, ['wait', 'done', 'fail'], true) ? $status : 'wait', 'error' => $error, 'payload' => $payload ?? $receipt->payload]);
        if ($receipt->operation === Receipt::SELL) {
            $attempt = DB::transaction(function () use ($receipt) {
                $attempt = AcquiringPayment::whereKey($receipt->attempt_id)->lockForUpdate()->firstOrFail();
                $attempt->update(['receipt_status' => match ($receipt->status) { 'done' => 'succeeded', 'fail' => 'canceled', default => 'pending' }]);

                return $attempt;
            });
            if ($was !== 'fail' && $receipt->status === 'fail') {
                OnlinePaymentTrouble::dispatch($attempt, 'receipt');
            }
        }

        return $receipt;
    }

    private function body(Receipt $receipt): array
    {
        $attempt = $receipt->attempt()->with('link.invoice')->firstOrFail();
        $invoice = $attempt->link->invoice;
        $self = $invoice->seller->party();
        $sum = round($receipt->amount, 2);

        return [
            'timestamp' => $receipt->created_at->format('d.m.Y H:i:s'),
            'external_id' => $receipt->external_id,
            'receipt' => [
                'client' => ['email' => $attempt->link->payer_email ?: 'none'],
                'company' => [
                    'email' => (string) (config('xcar.evotor.email') ?: config('xcar.company.email')),
                    'sno' => (string) config('xcar.evotor.sno'),
                    'inn' => (string) $self->inn,
                    'payment_address' => (string) config('xcar.evotor.payment_address'),
                ],
                'items' => [[
                    'name' => Str::limit($invoice->receiptTitle(), 128, ''),
                    'price' => $sum, 'quantity' => 1, 'measure' => 0, 'sum' => $sum,
                    'payment_method' => 'full_payment',
                    'payment_object' => 4,
                    'vat' => ['type' => Vat::kassaType($invoice->vatRate())],
                ]],
                'payments' => [['type' => 1, 'sum' => $sum]],
                'total' => $sum,
                'internet' => true,
            ],
        ];
    }
}
