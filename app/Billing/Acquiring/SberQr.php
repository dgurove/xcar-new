<?php

namespace App\Billing\Acquiring;

use App\Billing\Bank\SberApi;
use App\Billing\Documents\PaymentQr;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * «Плати QR» Сбера, API v3 без SDK: СБП напрямую на счёт ПРАЙМа, дешевле ЮKassa. Заказ на сумму → динамический QR НСПК
 * (`order_form_url`): на телефоне по нему открывается приложение банка, на компьютере его сканируют с `/pay`. Это не выписка
 * СберБизнеса (`SberApi`): другой шлюз, свои MemberID, ClientID и сертификат; общая только сборка mTLS.
 * Токен — client_credentials на каждый scope отдельно, держим его до истечения. Статусы Сбера приводятся к словам ЮKassa
 * (`pending` / `succeeded` / `canceled`), чтобы попытку сводили те же `SettleAcquiring` и `acquiring:sync`.
 * Чека Сбер не бьёт — его пробивает касса Эвотор (`Receipts\Actions\Fiscalize`).
 */
final class SberQr implements Gateway
{
    private const OK = '000000';

    public function name(): string
    {
        return 'sber_qr';
    }

    public function configured(): bool
    {
        return collect(['client_id', 'client_secret', 'member_id', 'tid', 'cert'])->every(fn ($k) => filled(config('xcar.sber_qr.'.$k)));
    }

    public function receipts(): bool
    {
        return false;
    }

    public function freshMinutes(): int
    {
        return (int) config('xcar.sber_qr.ttl');
    }

    public function create(PayLink $link, float $amount, string $returnUrl, string $via = 'sbp'): Checkout
    {
        $invoice = $link->invoice;
        $kop = (int) round($amount * 100);
        $at = self::now();
        $body = [
            'rq_uid' => self::uid(), 'rq_tm' => $at,
            'member_id' => (string) config('xcar.sber_qr.member_id'),
            'order_number' => 'xcar-'.$link->id.'-'.now()->format('ymdHis'),
            'order_create_date' => $at,
            'order_params_type' => [[
                'position_name' => Str::limit($invoice->receiptTitle(), 250, ''),
                'position_count' => 1,
                'position_sum' => $kop,
                'position_description' => Str::limit(PaymentQr::purpose($invoice), 250, ''),
            ]],
            'id_qr' => (string) config('xcar.sber_qr.tid'),
            'order_sum' => $kop,
            'currency' => '643',
            'description' => Str::limit(PaymentQr::purpose($invoice), 140, ''),
            'sbp_member_id' => (string) config('xcar.sber_qr.sbp_member_id'),
        ];
        $r = $this->call('order.create', '/qr/order/v3/creation', $body);
        if (blank($r['order_id'] ?? null) || blank($r['order_form_url'] ?? null)) {
            throw new RuntimeException('Сбер не создал заказ: '.self::error($r));
        }

        // Ссылку на нашу ссылку кладём сами: по ней `AcquiringPayment::adopt` заводит попытку, как у ЮKassa по `metadata.link`.
        return $this->checkout($r + ['order_sum' => $kop, 'metadata' => ['link' => (string) $link->id]]);
    }

    public function fetch(string $id): Checkout
    {
        return $this->checkout($this->status($id));
    }

    /**
     * Отмена в день оплаты (REVERSE) или возврат (REFUND) по операции оплаты; деньги возвращаются сразу, поэтому
     * id возврата — «заказ/запрос»: по заказу `fetchRefund` перечитывает статус.
     */
    public function refund(AcquiringPayment $attempt, float $amount): array
    {
        $order = $this->status($attempt->external_id);
        $pay = self::payOperation($order) ?? throw new RuntimeException('Сбер не нашёл оплату по заказу '.$attempt->external_id);
        $sameDay = substr((string) ($pay['operation_date_time'] ?? ''), 0, 10) === now()->format('Y-m-d');
        $full = abs($amount * 100 - (int) $pay['operation_sum']) < 1;
        $uid = self::uid();
        $this->call('order.cancel', '/qr/order/v3/cancel', [
            'rq_uid' => $uid, 'rq_tm' => self::now(),
            'order_id' => $attempt->external_id,
            'operation_type' => $sameDay && $full ? 'REVERSE' : 'REFUND',
            'operation_id' => (string) $pay['operation_id'],
            'auth_code' => (string) ($pay['auth_code'] ?? ''),
            'id_qr' => (string) config('xcar.sber_qr.tid'),
            'tid' => (string) config('xcar.sber_qr.tid'),
            'cancel_operation_sum' => (int) round($amount * 100),
            'operation_currency' => '643',
        ]);

        return ['id' => $attempt->external_id.'/'.$uid, 'status' => 'succeeded'];
    }

    public function fetchRefund(string $id): array
    {
        $order = Str::before($id, '/');
        $back = collect($this->status($order)['order_operation_params'] ?? [])->contains(fn ($op) => in_array(strtoupper((string) ($op['operation_type'] ?? '')), ['REFUND', 'REVERSE'], true));

        return ['id' => $id, 'status' => $back ? 'succeeded' : 'pending', 'payment_id' => $order];
    }

    /** Отозвать неоплаченный заказ: QR протух, а Сбер сам его не гасит — `acquiring:sync`, через `freshMinutes` и запас. */
    public function revoke(string $order): void
    {
        $this->call('order.revoke', '/qr/order/v3/revocation', ['rq_uid' => self::uid(), 'rq_tm' => self::now(), 'order_id' => $order]);
    }

    private function status(string $order): array
    {
        return $this->call('order.status', '/qr/order/v3/status', [
            'rq_uid' => self::uid(), 'rq_tm' => self::now(), 'order_id' => $order, 'tid' => (string) config('xcar.sber_qr.tid'),
        ]);
    }

    private function checkout(array $r): Checkout
    {
        $state = strtoupper((string) ($r['order_state'] ?? 'CREATED'));
        [$status, $reason] = match ($state) {
            'PAID', 'CONFIRMED', 'REVERSED', 'REFUNDED' => ['succeeded', null],
            // Отзываем только протухший QR (`revoke`) — для плательщика это «не оплатил вовремя».
            'REVOKED', 'EXPIRED' => ['canceled', 'expired_on_confirmation'],
            'DECLINED' => ['canceled', 'declined'],
            default => ['pending', null],
        };
        $pay = self::payOperation($r);
        // Сумму оплаты берём из операции; без неё оплаченный заказ не сводим — счёт закрылся бы не той суммой.
        $kop = $pay['operation_sum'] ?? $r['order_sum'] ?? null;
        if ($kop === null && $status === 'succeeded') {
            throw new RuntimeException('Сбер: заказ '.($r['order_id'] ?? '?').' оплачен, а операции оплаты в ответе нет');
        }

        return new Checkout(
            id: (string) $r['order_id'],
            status: $status,
            amount: round((int) $kop / 100, 2),
            income: $status === 'succeeded' ? round($kop / 100 * (1 - (float) config('xcar.sber_qr.fee') / 100), 2) : null,
            method: 'sbp',
            url: $r['order_form_url'] ?? null,
            receipt: null,
            raw: $r,
            cancelReason: $reason,
        );
    }

    private static function payOperation(array $r): ?array
    {
        return collect($r['order_operation_params'] ?? [])->first(fn ($op) => strtoupper((string) ($op['operation_type'] ?? '')) === 'PAY');
    }

    private function call(string $scope, string $path, array $body): array
    {
        $r = $this->http()->withToken($this->token($scope))->withHeaders(['RqUID' => $body['rq_uid']])
            ->asJson()->post($this->url($path), $body);
        if ($r->failed()) {
            throw new RuntimeException('Сбер '.$r->status().': '.(is_array($r->json()) ? self::error($r->json()) : Str::limit($r->body(), 200)));
        }
        $json = (array) $r->json();
        if (filled($json['error_code'] ?? null) && $json['error_code'] !== self::OK) {
            throw new RuntimeException('Сбер: '.self::error($json));
        }

        return $json;
    }

    /** Токен на один scope; живёт `expires_in`, держим на минуту меньше. */
    private function token(string $scope): string
    {
        return Cache::lock('sber-qr:token:'.$scope, 20)->block(15, function () use ($scope) {
            if ($token = Cache::get('sber-qr:token:'.$scope)) {
                return $token;
            }
            $r = $this->http()->asForm()
                ->withBasicAuth((string) config('xcar.sber_qr.client_id'), (string) config('xcar.sber_qr.client_secret'))
                ->withHeaders(['RqUID' => self::uid(), 'x-ibm-client-id' => (string) config('xcar.sber_qr.client_id')])
                ->post($this->url('/tokens/v3/oauth'), ['grant_type' => 'client_credentials', 'scope' => 'https://api.sberbank.ru/qr/'.$scope]);
            $token = $r->json('access_token') ?? throw new RuntimeException('Сбер не выдал токен '.$scope.': '.$r->status().' '.Str::limit($r->body(), 200));
            Cache::put('sber-qr:token:'.$scope, $token, max(30, (int) $r->json('expires_in', 60) - 60));

            return $token;
        });
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('«Плати QR» Сбера не подключён: нет SBER_QR_CLIENT_ID, SBER_QR_MEMBER_ID, SBER_QR_TID или сертификата');
        }

        return SberApi::mtls((string) config('xcar.sber_qr.cert'), config('xcar.sber_qr.cert_password'), config('xcar.sber_qr.ca'))->timeout(20);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('xcar.sber_qr.url'), '/').$path;
    }

    private static function error(array $r): string
    {
        return trim(implode(' ', Arr::only($r, ['error_code', 'error_description']))) ?: 'без описания';
    }

    /** RqUID Сбера — 32 шестнадцатеричных знака. */
    private static function uid(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function now(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
