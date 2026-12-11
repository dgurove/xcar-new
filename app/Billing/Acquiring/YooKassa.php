<?php

namespace App\Billing\Acquiring;

use App\Billing\Vat;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ЮKassa, Payments API v3 без SDK: платёж с `capture: true` и переходом на её страницу (карта, СБП, SberPay),
 * чек 54-ФЗ одной позицией «Услуги подбора …» на сумму платежа (услуга оказана — полный расчёт, НДС ставкой счёта) — строк
 * счёта плательщик не видит. «Чеки от ЮKassa» уходят только на почту: без неё платёж с чеком не создаётся. С 04.12.2026 ЮKassa чеки
 * не пробивает (флаг `xcar.yookassa.receipt` выключен) — чек по её оплате бьёт касса Эвотор (`SettleAcquiring` → `Fiscalize`).
 * `Idempotence-Key` создания — от тела запроса и получасового окна: обрыв или 5xx повторяются тем же ключом, и ЮKassa
 * отдаёт уже заведённый платёж, а не второй. Платёж, о котором мы так и не узнали, найдётся по `metadata.link`
 * (уведомление, `AcquiringPayment::adopt`). С 01.12.2026 к сумме — надбавка за карту (`surcharge`), в чеке второй позицией.
 */
final class YooKassa implements Gateway
{
    public function name(): string
    {
        return 'yookassa';
    }

    public function configured(): bool
    {
        return filled(config('xcar.yookassa.shop_id')) && filled(config('xcar.yookassa.secret'));
    }

    public function receipts(): bool
    {
        return (bool) config('xcar.yookassa.receipt');
    }

    public function freshMinutes(): int
    {
        return AcquiringPayment::FRESH_MINUTES;
    }

    /** Надбавка ЮKassa на эту сумму (`xcar.yookassa.surcharge`, 3,4 %), см. `Surcharge`. */
    public static function surcharge(float $amount): float
    {
        return Surcharge::of($amount, Surcharge::rate('yookassa', 'card'));
    }

    public static function cap(float $amount): float
    {
        return Surcharge::cap($amount, Surcharge::rate('yookassa', 'card'));
    }

    /** Сколько спишут через ЮKassa за эту сумму счёта: с лимитом и надбавкой — то, что на `/pay`. */
    public static function total(float $amount): float
    {
        return Surcharge::total($amount, Surcharge::rate('yookassa', 'card'));
    }

    public function create(PayLink $link, float $amount, string $returnUrl, string $via = 'card'): Checkout
    {
        $invoice = $link->invoice;
        $amount = self::cap($amount);
        $extra = self::surcharge($amount);
        // Машина — только в описании платежа: в чеке (тег 1030) остаётся проверенная услуга (`receiptTitle`).
        $what = 'Оплата по счёту '.$invoice->label().' от '.$invoice->issued_at->format('d.m.Y').(($car = $invoice->carLine()) ? ', '.$car : '');
        $body = [
            'amount' => self::money($amount + $extra),
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $returnUrl],
            'description' => Str::limit($what, 125, ''),
            'metadata' => ['link' => (string) $link->id, 'invoice' => (string) $invoice->id, 'surcharge' => number_format($extra, 2, '.', '')],
        ];
        if (config('xcar.yookassa.receipt')) {
            $body['receipt'] = $this->receipt($link, $amount, $extra);
        }

        $key = 'pay-'.$link->id.'-'.sha1(json_encode($body).'|'.intdiv(time(), AcquiringPayment::FRESH_MINUTES * 60));

        return $this->checkout($this->http()->retry(3, 1500, self::transient(...))->withHeaders(['Idempotence-Key' => $key])->post('/payments', $body)->throw()->json());
    }

    public function fetch(string $id): Checkout
    {
        return $this->checkout($this->http()->get('/payments/'.rawurlencode($id))->throw()->json());
    }

    public function refund(AcquiringPayment $attempt, float $amount): array
    {
        $body = ['payment_id' => $attempt->external_id, 'amount' => self::money($amount)];
        // С чеками ЮKassa (флаг `receipt`): полный возврат она пробивает по чеку платежа сама, частичный — только со своим чеком.
        // Без них возврат прихода бьёт касса (`ReceiptForSbp`, `RefundAcquiring`).
        $full = $attempt->refunded < 0.005 && abs($amount - $attempt->amount) < 0.005;
        if (config('xcar.yookassa.receipt') && ! $full) {
            $body['receipt'] = $this->receipt($attempt->link, $amount);
        }
        $refund = $this->http()->retry(3, 1500, self::transient(...))
            ->withHeaders(['Idempotence-Key' => 'refund-'.$attempt->id.'-'.round($attempt->refunded * 100)])->post('/refunds', $body)->throw()->json();
        if (($refund['status'] ?? null) === 'canceled') {
            throw new RuntimeException('ЮKassa отклонила возврат: '.data_get($refund, 'cancellation_details.reason', 'без причины'));
        }

        return ['id' => (string) $refund['id'], 'status' => (string) $refund['status']];
    }

    public function fetchRefund(string $id): array
    {
        $r = $this->http()->get('/refunds/'.rawurlencode($id))->throw()->json();

        return ['id' => (string) $r['id'], 'status' => (string) $r['status'], 'payment_id' => (string) ($r['payment_id'] ?? '')];
    }

    /** Повторять стоит обрыв и 5xx: с тем же ключом ЮKassa не заведёт второй платёж или возврат. */
    private static function transient(\Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError());
    }

    /**
     * Чек: покупатель — почта плательщика (чеки от ЮKassa уходят только на неё, телефон не нужен; имени нет — 18.11.2026), позиция одна.
     * ПРАЙМ продаёт только услугу подбора, поэтому признаки позиции — «Услуга» и «Полный расчёт», без настройки.
     */
    private function receipt(PayLink $link, float $amount, float $extra = 0): array
    {
        $invoice = $link->invoice;
        $customer = array_filter([
            'email' => $link->receiptEmail() ?: null,
        ]);

        return [
            'customer' => $customer,
            'items' => [[
                'description' => Str::limit($invoice->receiptTitle(), 128, ''),
                'quantity' => 1,
                'amount' => self::money($amount),
                'vat_code' => Vat::receiptCode($invoice->vatRate()),
                'payment_subject' => 'service',
                'payment_mode' => 'full_payment',
            ], ...($extra > 0 ? [[
                'description' => 'Комиссия за оплату картой',
                'quantity' => 1,
                'amount' => self::money($extra),
                'vat_code' => Vat::receiptCode($invoice->vatRate()),
                'payment_subject' => 'service',
                'payment_mode' => 'full_payment',
            ]] : [])],
        ];
    }

    private function checkout(array $p): Checkout
    {
        return new Checkout(
            id: (string) $p['id'],
            status: (string) $p['status'],
            amount: (float) data_get($p, 'amount.value'),
            income: data_get($p, 'income_amount.value') !== null ? (float) data_get($p, 'income_amount.value') : null,
            method: data_get($p, 'payment_method.type'),
            url: data_get($p, 'confirmation.confirmation_url'),
            receipt: data_get($p, 'receipt_registration'),
            raw: $p,
            cancelReason: data_get($p, 'cancellation_details.reason'),
            // Надбавка — в метаданных платежа: её знает и платёж, найденный уведомлением, а не только ответ на создание.
            surcharge: (float) data_get($p, 'metadata.surcharge', 0),
        );
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('ЮKassa не подключена: нет YOOKASSA_SHOP_ID и YOOKASSA_SECRET_KEY');
        }

        return Http::baseUrl(rtrim((string) config('xcar.yookassa.url'), '/'))
            ->withBasicAuth((string) config('xcar.yookassa.shop_id'), (string) config('xcar.yookassa.secret'))
            ->acceptJson()->asJson()->timeout(20)->connectTimeout(8);
    }

    private static function money(float $amount): array
    {
        return ['value' => number_format($amount, 2, '.', ''), 'currency' => 'RUB'];
    }
}
