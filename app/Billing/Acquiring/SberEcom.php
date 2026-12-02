<?php

namespace App\Billing\Acquiring;

use App\Billing\Documents\PaymentQr;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * СБП через шлюз интернет-эквайринга Сбера (02.12.2026, Сбер на заявку по QR.API: «приём по СБП — через шлюз банка, прямой
 * протокол»; тестового контура не дали — по документации ecom.yaml 1.1.13). Заказ `register.do` с `qrType` DYNAMIC_QR_SBP —
 * одноразовая ссылка НСПК на точную сумму (`sbpPayload`, qr.nspk.ru): на компьютере её QR сканируют с `/pay`, на телефоне
 * она открывает приложение банка. Об оплате шлюз шлёт уведомление (`/hooks/sber-ecom`, без подписи — статус перечитываем
 * `getOrderStatusExtended.do`), протухший заказ гасит сам (`sessionTimeoutSecs`). Возврат — `refund.do`.
 * Вход — логин и пароль в теле запроса, сертификата клиента нет; сервер — на корне Минцифры (`resources/certs`).
 * Статусы приводятся к словам ЮKassa (`pending` / `succeeded` / `canceled`), чтобы попытку сводили те же `SettleAcquiring`
 * и `acquiring:sync`. Чек — касса Эвотор (`Receipts\Actions\Fiscalize`), шлюзу корзину не передаём.
 */
final class SberEcom implements Gateway
{
    /** `actionCode` шлюза «истёк срок ожидания оплаты». */
    private const EXPIRED = -2007;

    public function name(): string
    {
        return 'sber_ecom';
    }

    public function configured(): bool
    {
        return filled(config('xcar.sber_ecom.login')) && filled(config('xcar.sber_ecom.password'));
    }

    public function receipts(): bool
    {
        return false;
    }

    public function freshMinutes(): int
    {
        return (int) config('xcar.sber_ecom.ttl');
    }

    public function create(PayLink $link, float $amount, string $returnUrl): Checkout
    {
        $invoice = $link->invoice;
        $body = array_filter([
            'orderNumber' => 'xcar-'.$link->id.'-'.now()->format('ymdHis'),
            'amount' => (int) round($amount * 100),
            'currency' => '643',
            'returnUrl' => $returnUrl,
            'description' => Str::limit(PaymentQr::purpose($invoice), 99, ''),
            // Банк уведомляет плательщика об операции на эту почту (требование регулятора в документации шлюза).
            'email' => $link->receiptEmail(),
            // Чуть дольше нашей страницы QR: «Оплатить» заведёт новый заказ раньше, чем шлюз погасит этот.
            'sessionTimeoutSecs' => ($this->freshMinutes() + 5) * 60,
            'dynamicCallbackUrl' => rtrim((string) config('app.url'), '/').'/hooks/sber-ecom',
            'jsonParams' => ['qrType' => 'DYNAMIC_QR_SBP', 'sbp.scenario' => 'C2B'],
        ], fn ($v) => $v !== null && $v !== '');
        $r = $this->call('register.do', $body);
        $payload = data_get($r, 'externalParams.sbpPayload');
        if (blank($r['orderId'] ?? null) || blank($payload)) {
            throw new RuntimeException('Сбер не выдал QR СБП: '.self::error($r));
        }

        // Ссылку на нашу ссылку кладём сами: по ней `AcquiringPayment::adopt` заводит попытку, как у ЮKassa по `metadata.link`.
        return new Checkout(
            id: (string) $r['orderId'], status: 'pending', amount: $body['amount'] / 100, income: null, method: 'sbp',
            url: (string) $payload, receipt: null,
            raw: $r + ['orderNumber' => $body['orderNumber'], 'metadata' => ['link' => (string) $link->id]],
        );
    }

    public function fetch(string $id): Checkout
    {
        return $this->checkout($id, $this->status($id));
    }

    /**
     * Возврат: СБП у шлюза только одностадийный, отмены нет — всегда `refund.do`. Ключ `externalRefundId` — из попытки и
     * уже возвращённого у нас: сбой между ответом шлюза и нашей записью — повтор «Вернуть» идёт с тем же ключом, и шлюз
     * отдаёт тот же возврат, а не второй (`RefundAcquiring`). Деньги шлюз возвращает не сразу, поэтому id —
     * «заказ/ключ/сколько всего вернуть в копейках», статус перечитывает `fetchRefund` по сумме возвращённого.
     */
    public function refund(AcquiringPayment $attempt, float $amount): array
    {
        $done = (int) round($attempt->refunded * 100);
        $kop = (int) round($amount * 100);
        $key = 'xcar-a'.$attempt->id.'-r'.$done;
        $this->call('refund.do', [
            'orderId' => $attempt->external_id,
            'amount' => $kop,
            'jsonParams' => ['externalRefundId' => $key],
        ]);

        return ['id' => $attempt->external_id.'/'.$key.'/'.($done + $kop), 'status' => 'pending'];
    }

    public function fetchRefund(string $id): array
    {
        [$order, , $want] = array_pad(explode('/', $id, 3), 3, null);
        $refunded = (int) data_get($this->status($order), 'paymentAmountInfo.refundedAmount', 0);

        return ['id' => $id, 'status' => $refunded >= (int) $want ? 'succeeded' : 'pending', 'payment_id' => $order];
    }

    /** Время оплаты по шлюзу (`depositedDate`, мс) — для реестра бухгалтеру; нет — null. */
    public static function paidAt(array $raw): ?Carbon
    {
        $ms = $raw['depositedDate'] ?? $raw['authDateTime'] ?? null;

        return is_numeric($ms) && $ms > 0 ? Carbon::createFromTimestampMs((int) $ms)->timezone(config('app.timezone')) : null;
    }

    private function status(string $order): array
    {
        return $this->call('getOrderStatusExtended.do', ['orderId' => $order]);
    }

    private function checkout(string $id, array $r): Checkout
    {
        $paid = (int) (data_get($r, 'paymentAmountInfo.approvedAmount') ?: data_get($r, 'paymentAmountInfo.depositedAmount') ?: 0);
        [$status, $reason] = match ((int) ($r['orderStatus'] ?? 0)) {
            // 2 — оплачен; 4 — по нему был возврат, но оплата была (возврат ведёт `refund_status`).
            2, 4 => ['succeeded', null],
            // 3 — отменён: у СБП отмены после оплаты нет, но если деньги прошли — это оплата.
            3 => $paid > 0 ? ['succeeded', null] : ['canceled', 'canceled_by_merchant'],
            6 => ['canceled', (int) ($r['actionCode'] ?? 0) === self::EXPIRED ? 'expired_on_confirmation' : 'declined'],
            // Заказ «не оплачен» спустя час после конца его жизни — шлюз уже не примет оплату: не ждём вечно.
            default => self::stale($r) ? ['canceled', 'expired_on_confirmation'] : ['pending', null],
        };
        // Сумма оплаты — из подтверждённой; без неё оплаченный заказ не сводим — счёт закрылся бы не той суммой.
        $kop = $paid ?: ($status === 'succeeded' ? null : (int) ($r['amount'] ?? 0));
        if ($kop === null) {
            throw new RuntimeException('Сбер: заказ '.$id.' оплачен, а суммы оплаты в ответе нет');
        }
        $fee = (int) data_get($r, 'paymentAmountInfo.feeAmount', 0);
        $income = $fee > 0 ? ($kop - $fee) / 100 : round($kop / 100 * (1 - (float) config('xcar.sber_ecom.fee') / 100), 2);
        // Чья ссылка — из нашего номера заказа `xcar-{ссылка}-{время}` (по нему `adopt` заводит потерянную попытку).
        $link = preg_match('/^xcar-(\d+)-/', (string) ($r['orderNumber'] ?? ''), $m) ? $m[1] : null;

        return new Checkout(
            id: $id,
            status: $status,
            amount: round($kop / 100, 2),
            income: $status === 'succeeded' ? round($income, 2) : null,
            method: 'sbp',
            url: null,
            receipt: null,
            raw: $r + ['metadata' => ['link' => $link]],
            cancelReason: $reason,
        );
    }

    private static function stale(array $r): bool
    {
        $at = $r['date'] ?? null; // регистрация заказа, мс

        return (int) ($r['orderStatus'] ?? 0) === 0 && is_numeric($at)
            && Carbon::createFromTimestampMs((int) $at)->lt(now()->subMinutes((int) config('xcar.sber_ecom.ttl') + 5 + 60));
    }

    private function call(string $method, array $body): array
    {
        $r = $this->http()->post($this->url($method), [
            'userName' => (string) config('xcar.sber_ecom.login'),
            'password' => (string) config('xcar.sber_ecom.password'),
        ] + $body);
        if ($r->failed()) {
            throw new RuntimeException('Сбер '.$method.' '.$r->status().': '.(is_array($r->json()) ? self::error($r->json()) : Str::limit($r->body(), 200)));
        }
        $json = (array) $r->json();
        if ((string) ($json['errorCode'] ?? '0') !== '0') {
            throw new RuntimeException('Сбер '.$method.': '.self::error($json));
        }

        return $json;
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Шлюз Сбера не подключён: нет SBER_ECOM_LOGIN или SBER_ECOM_PASSWORD');
        }
        $ca = (string) config('xcar.sber_ecom.ca');

        return Http::withOptions(['verify' => $ca !== '' ? $ca : true])->asJson()->acceptJson()->timeout(20)->connectTimeout(10);
    }

    private function url(string $method): string
    {
        return rtrim((string) config('xcar.sber_ecom.url'), '/').'/'.$method;
    }

    private static function error(array $r): string
    {
        return trim(implode(' ', Arr::only($r, ['errorCode', 'errorMessage']))) ?: 'без описания';
    }
}
