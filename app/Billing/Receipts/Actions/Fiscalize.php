<?php

namespace App\Billing\Receipts\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\PayLink;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use App\Billing\Events\OnlinePaymentTrouble;
use App\Billing\Invoice;
use App\Billing\Payment;
use App\Billing\Receipts\Evotor;
use App\Billing\Receipts\Jobs\CheckReceipt;
use App\Billing\Receipts\Receipt;
use App\Billing\Seller;
use App\Billing\Vat;
use App\Telegram\Jobs\NotifyOwner;
use App\Telegram\Messages\ReceiptState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Чек 54-ФЗ кассой Эвотор по оплате счёта, которую провайдер сам не пробил: СБП по QR-наклейке (найденная выпиской или
 * привязанная руками), «Плати QR», шлюз Сбера и ЮKassa (с 04.12.2026 она чеки не пробивает). Вид тот же, что у ЮKassa (`YooKassa::receipt`): одна позиция (с надбавкой за карту — две), услуга, полный расчёт,
 * НДС ставкой счёта. Чек — на почту плательщика ссылки, иначе контрагента счёта или менеджера, иначе на нашу.
 * Приход — после оплаты, возврат прихода — когда оплату отменили (`PaymentVoided`) или вернули переплату.
 * Документ заводится строкой до запроса, `external_id` — от оплаты: сбой между кассой и нами повторяет тот же документ,
 * второго чека не будет. Итог кассы дочитывает `check` (`acquiring:sync`). Касса не подключена — чеков нет вовсе.
 * Статус прихода по попытке — в её `receipt_status` словами ЮKassa; не пробился — `OnlinePaymentTrouble`.
 * Итог кассы после первой отправки дочитывает `CheckReceipt` (секунды), запасной — `acquiring:sync` (раз в 5 минут).
 * Надбавка за карту и SberPay шлюза Сбера — второй позицией (`cardFee`).
 * Пробит или не пробился — владельцу в Telegram (`ReceiptState`, 03.12.2026), висит — `receipts:watch`.
 */
final class Fiscalize
{
    public function __construct(private Evotor $kassa) {}

    /**
     * Приход по оплате счёта; без оплаты (`$payment` null) — по попытке: деньги пришли, а счёт уже был закрыт иначе
     * (переплата) — чек всё равно нужен.
     */
    public function sell(?Payment $payment, float $amount, ?AcquiringPayment $attempt = null): ?Receipt
    {
        if (! $this->kassa->configured() || (! $payment && ! $attempt)) {
            return null;
        }
        $attempt?->update(['receipt_status' => 'pending']);

        return $this->issue($payment, $attempt, Receipt::SELL, $amount, ($payment ? 'xcar-p'.$payment->id : 'xcar-a'.$attempt->id).'-sell');
    }

    /**
     * Возврат прихода — только если приход по этой оплате (или попытке) был. Сумма не названа — весь приход без уже
     * возвращённого: отменили оплату целиком.
     */
    public function refund(Payment|AcquiringPayment $of, ?float $amount = null): ?Receipt
    {
        $key = $of instanceof Payment ? 'payment_id' : 'attempt_id';
        $sold = Receipt::where($key, $of->id)->where('operation', Receipt::SELL)->first();
        if (! $sold || ! $this->kassa->configured()) {
            return null;
        }
        $back = Receipt::where($key, $of->id)->where('operation', Receipt::REFUND);
        $amount ??= round($sold->amount - (clone $back)->sum('amount'), 2);
        if ($amount <= 0) {
            return null;
        }

        return $this->issue($sold->payment, $sold->attempt, Receipt::REFUND, $amount, $sold->external_id.'-refund-'.($back->count() + 1));
    }

    /**
     * Приход по строке выписки без счёта: заплатили по наклейке на месте или проверяли QR (`receipts:sell-tx`). Позиция —
     * названная, НДС — ставка ПРАЙМа; запрос хранится в документе, чтобы его можно было отправить снова.
     */
    public function sellTransaction(Transaction $tx, string $title, string $email, ?float $amount = null): ?Receipt
    {
        if (! $this->kassa->configured()) {
            return null;
        }
        $sum = round($amount ?? SbpLink::gross($tx), 2);
        $receipt = Receipt::firstOrCreate(['external_id' => 'xcar-tx'.$tx->id.'-sell'], ['operation' => Receipt::SELL, 'amount' => $sum, 'status' => 'new']);
        if ($receipt->wasRecentlyCreated) {
            $self = Seller::Prime->party();
            $receipt->update(['payload' => ['request' => $this->document($receipt, $title, $email, (string) $self->inn, Seller::Prime->vatRate())]]);
        }

        return $receipt->status === 'new' ? $this->first($receipt) : $receipt;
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

    private function issue(?Payment $payment, ?AcquiringPayment $attempt, string $operation, float $amount, string $external): Receipt
    {
        $receipt = Receipt::firstOrCreate(['external_id' => $external], [
            'payment_id' => $payment?->id, 'attempt_id' => $attempt?->id, 'operation' => $operation, 'amount' => round($amount, 2), 'status' => 'new',
        ]);

        return $receipt->status === 'new' ? $this->first($receipt) : $receipt;
    }

    /** Первая отправка: касса ответила «wait» — итог дочитывает `CheckReceipt` через секунды, а не `acquiring:sync` через минуты. */
    private function first(Receipt $receipt): Receipt
    {
        $receipt = $this->send($receipt);
        if ($receipt->status === 'wait') {
            CheckReceipt::soon($receipt);
        }

        return $receipt;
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
        // Ответ кассы ложится рядом с запросом (`request` нужен повтору и почте чека в сообщении владельцу).
        $receipt->update(['status' => in_array($status, ['wait', 'done', 'fail'], true) ? $status : 'wait', 'error' => $error,
            'payload' => $payload ? [...($receipt->payload ?? []), ...$payload] : $receipt->payload]);
        if ($was !== $receipt->status && in_array($receipt->status, ['done', 'fail'], true)) {
            // Владельцу — лично и всегда; `OnlinePaymentTrouble` ниже — сотрудникам «Денег» (их лента и Telegram).
            NotifyOwner::dispatch(new ReceiptState($receipt, $receipt->status));
        }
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
        if ($request = data_get($receipt->payload, 'request')) {
            return $request;
        }
        $invoice = self::invoiceOf($receipt);

        return $this->document($receipt, $invoice->receiptTitle(), self::email($receipt), (string) $invoice->seller->party()->inn, $invoice->vatRate(), self::cardFee($receipt));
    }

    /**
     * Надбавка за карту и SberPay шлюза Сбера (`Acquiring\Surcharge`) — второй позицией «Комиссия за оплату картой», как было в
     * чеке ЮKassa (05.12.2026). Только в чеке на весь платёж (приход или полный возврат); копейки СБП по наклейке — не надбавка.
     */
    private static function cardFee(Receipt $receipt): float
    {
        $attempt = $receipt->attempt_id ? AcquiringPayment::find($receipt->attempt_id) : null;

        return $attempt && $attempt->via === 'card' && $attempt->surcharge > 0 && abs($receipt->amount - $attempt->amount) < 0.005
            ? round($attempt->surcharge, 2) : 0.0;
    }

    /** Куда ушёл (уйдёт) чек: почта плательщика ссылки, иначе контрагента счёта, менеджера, наша. Им же — сообщение владельцу. */
    public static function email(Receipt $receipt): string
    {
        if ($sent = data_get($receipt->payload, 'request.receipt.client.email')) {
            return (string) $sent;
        }
        if (! $receipt->payment_id && ! $receipt->attempt_id) {
            return (string) config('xcar.company.email');
        }
        $attempt = $receipt->attempt_id ? AcquiringPayment::with('link')->find($receipt->attempt_id) : null;
        $invoice = self::invoiceOf($receipt);

        return (string) (($receipt->payment_id ? PayLink::where('payment_id', $receipt->payment_id)->value('payer_email') : null) ?: $attempt?->link?->receiptEmail()
            ?: $invoice->party?->email ?: $invoice->manager()?->email ?: config('xcar.company.email'));
    }

    private static function invoiceOf(Receipt $receipt): Invoice
    {
        $payment = $receipt->payment_id ? Payment::with('invoice.party')->findOrFail($receipt->payment_id) : null;

        return $payment?->invoice ?? Invoice::withoutGlobalScope('demo')->with('party')->findOrFail(AcquiringPayment::with('link')->findOrFail($receipt->attempt_id)->link->invoice_id);
    }

    private function document(Receipt $receipt, string $title, string $email, string $inn, ?int $vat, float $fee = 0): array
    {
        $sum = round($receipt->amount, 2);
        $item = fn (string $name, float $price) => [
            'name' => Str::limit($name, 128, ''),
            'price' => $price, 'quantity' => 1, 'measure' => 0, 'sum' => $price,
            'payment_method' => 'full_payment',
            'payment_object' => 4,
            'vat' => ['type' => Vat::kassaType($vat)],
        ];
        $items = $fee > 0 && $fee < $sum
            ? [$item($title, round($sum - $fee, 2)), $item('Комиссия за оплату картой', $fee)]
            : [$item($title, $sum)];

        return [
            'timestamp' => $receipt->created_at->format('d.m.Y H:i:s'),
            'external_id' => $receipt->external_id,
            'receipt' => [
                'client' => ['email' => $email],
                'company' => [
                    'email' => (string) (config('xcar.evotor.email') ?: config('xcar.company.email')),
                    'sno' => (string) config('xcar.evotor.sno'),
                    'inn' => $inn,
                    'payment_address' => (string) config('xcar.evotor.payment_address'),
                ],
                'items' => $items,
                'payments' => [['type' => 1, 'sum' => $sum]],
                'total' => $sum,
                'internet' => true,
            ],
        ];
    }
}
