<?php

namespace App\Billing\Receipts;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * «Цифровая касса» Эвотора, API v5 (коннектор АТОЛ Онлайн, docs.evotor.cloud/docs/api): логин и пароль интеграции → токен на сутки,
 * документ — `POST /{group}/{sell|sell_refund}`, ответ «wait» и uuid, итог — `GET /{group}/report/{uuid}` (done | fail | wait).
 * Токен держим 20 часов; истёк раньше — один раз заново. `external_id` у Эвотора уникален: повтор с тем же не пробьёт второй чек.
 */
final class Evotor
{
    public function configured(): bool
    {
        return collect(['login', 'password', 'group', 'sno'])->every(fn ($k) => filled(config('xcar.evotor.'.$k)));
    }

    /** @return array{uuid: ?string, status: string, error: ?string} */
    public function register(string $operation, array $body): array
    {
        return self::state($this->call(fn (PendingRequest $h) => $h->post('/'.config('xcar.evotor.group').'/'.$operation, $body)));
    }

    /** @return array{uuid: ?string, status: string, error: ?string, payload: ?array} */
    public function report(string $uuid): array
    {
        $r = $this->call(fn (PendingRequest $h) => $h->get('/'.config('xcar.evotor.group').'/report/'.rawurlencode($uuid)));

        return self::state($r) + ['payload' => $r['payload'] ?? null];
    }

    private function call(callable $send): array
    {
        $r = $send($this->http()->withHeaders(['Token' => $this->token()]));
        // Токен истёк раньше наших 20 часов (у Эвотора их несколько, срок общий с первым) — 401 и код 10 MissingToken: один раз
        // заново. С 401 приходит и код 33 (тот же external_id одновременно) — повтор отдаст uuid первого, вреда нет.
        if ((int) data_get($r->json(), 'error.code') === 10 || $r->status() === 401) {
            Cache::forget('evotor:token');
            $r = $send($this->http()->withHeaders(['Token' => $this->token()]));
        }
        if ($r->serverError() || ! is_array($r->json())) {
            throw new RuntimeException('Эвотор '.$r->status().': '.Str::limit($r->body(), 200));
        }

        return $r->json();
    }

    private function token(): string
    {
        return Cache::remember('evotor:token', now()->addHours(20), function () {
            $r = $this->http()->post('/getToken', ['login' => config('xcar.evotor.login'), 'pass' => config('xcar.evotor.password')]);

            return $r->json('token') ?? throw new RuntimeException('Эвотор не выдал токен: '.(data_get($r->json(), 'error.text') ?? $r->status()));
        });
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Касса Эвотор не подключена: нет EVOTOR_LOGIN, EVOTOR_PASSWORD, EVOTOR_GROUP или EVOTOR_SNO');
        }

        return Http::baseUrl(rtrim((string) config('xcar.evotor.url'), '/'))->acceptJson()->asJson()->timeout(20)->connectTimeout(8);
    }

    private static function state(array $r): array
    {
        $error = data_get($r, 'error.text');

        return ['uuid' => $r['uuid'] ?? null, 'status' => (string) ($r['status'] ?? ($error ? 'fail' : 'wait')), 'error' => $error ? Str::limit((string) $error, 250, '') : null];
    }
}
