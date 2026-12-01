<?php

namespace App\Billing\Receipts\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayLink;
use App\Billing\Events\OnlinePaymentTrouble;
use App\Billing\Payment;
use App\Billing\Receipts\Evotor;
use App\Billing\Receipts\Receipt;
use App\Billing\Vat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Чек 54-ФЗ кассой Эвотор по оплате счёта, которую провайдер сам не пробил: СБП по QR-наклейке (найденная выпиской или
 * привязанная руками) и «Плати QR» Сбера. Вид тот же, что у ЮKassa (`YooKassa::receipt`): одна позиция, услуга, полный расчёт,
 * НДС ставкой счёта. Чек — на почту плательщика ссылки, иначе контрагента счёта или менеджера, иначе на нашу.
 * Приход — после оплаты, возврат прихода — когда оплату отменили (`PaymentVoided`) или вернули переплату.
 * Документ заводится строкой до запроса, `external_id` — от оплаты: сбой между кассой и нами повторяет тот же документ,
 * второго чека не будет. Итог кассы дочитывает `check` (`acquiring:sync`). Касса не подключена — чеков нет вовсе.
 * Статус прихода по попытке — в её `receipt_status` словами ЮKassa; не пробился — `OnlinePaymentTrouble`.
 */
final class Fiscalize
{
    public function __construct(private Evotor $kassa) {}

    public function sell(Payment $payment, float $amount, ?AcquiringPayment $attempt = null): ?Receipt
    {
        if (! $this->kassa->configured()) {
            return null;
        }
        $attempt?->update(['receipt_status' => 'pending']);

        return $this->issue($payment, $attempt, Receipt::SELL, $amount, 'xcar-p'.$payment->id.'-sell');
    }

    /** Возврат прихода — только если приход по этой оплате был. */
    public function refund(Payment $payment, float $amount): ?Receipt
    {
        $sold = Receipt::where('payment_id', $payment->id)->where('operation', Receipt::SELL)->first();
        if (! $sold || ! $this->kassa->configured()) {
            return null;
        }
        $n = Receipt::where('payment_id', $payment->id)->where('operation', Receipt::REFUND)->count();

        return $this->issue($payment, $sold->attempt, Receipt::REFUND, $amount, 'xcar-p'.$payment->id.'-refund-'.($n + 1));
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

    private function issue(Payment $payment, ?AcquiringPayment $attempt, string $operation, float $amount, string $external): Receipt
    {
        $receipt = Receipt::firstOrCreate(['external_id' => $external], [
            'payment_id' => $payment->id, 'attempt_id' => $attempt?->id, 'operation' => $operation, 'amount' => round($amount, 2), 'status' => 'new',
        ]);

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
        if ($receipt->operation === Receipt::SELL && $receipt->attempt_id) {
            $attempt = DB::transaction(function () use ($receipt) {
                $attempt = AcquiringPayment::whereKey($receipt->attempt_id)->lockForUpdate()->firstOrFail();
                $attempt->update(['receipt_status' => match ($receipt->status) {
                    'done' => 'succeeded',
                    'fail' => 'canceled',
                    default => 'pending',
                }]);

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
        $payment = Payment::with('invoice.party')->findOrFail($receipt->payment_id);
        $invoice = $payment->invoice;
        $sum = round($receipt->amount, 2);
        $email = PayLink::where('payment_id', $payment->id)->value('payer_email')
            ?: $invoice->party?->email ?: $invoice->manager()?->email ?: config('xcar.company.email');

        return [
            'timestamp' => $receipt->created_at->format('d.m.Y H:i:s'),
            'external_id' => $receipt->external_id,
            'receipt' => [
                'client' => ['email' => (string) $email],
                'company' => [
                    'email' => (string) (config('xcar.evotor.email') ?: config('xcar.company.email')),
                    'sno' => (string) config('xcar.evotor.sno'),
                    'inn' => (string) $invoice->seller->party()->inn,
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
