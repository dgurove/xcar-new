<?php

namespace App\Billing\Acquiring;

use App\Billing\Bank\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * СБП по QR-наклейке ПРАЙМа (01.12.2026): у Сбера нет API на этот код, поэтому попытка — наше обещание суммы. Ссылка —
 * статическая ссылка НСПК с `sum` в копейках (банк подставит сумму, если умеет), плательщик платит в приложении банка, а
 * оплату находит выписка: строка СБП с той же суммой, что у ровно одной ждущей попытки (`Actions\ClaimSbpPayment` →
 * `payout_tx_id`; Сбер зачисляет за вычетом комиссии 0,7 %, сумма плательщика — `gross`). Ждут две попытки на одну сумму — вторая получает копейки сверху (`surcharge`), в счёт они не ложатся.
 * Статус здесь читается из нашей же базы; возврата у такого QR нет — только переводом из СберБизнеса. Чек — Эвотор.
 */
final class SbpLink implements Gateway
{
    /**
     * Метка «на QR смотрят»: пока она есть, выписка забирается раз в 5 с, а не в минуту (`bank:watch`). Сбер отдаёт строку
     * сразу после оплаты (замер 02.12.2026: операция 11:07:23, у нас 11:08:08 — всё ожидание было тактом выписки).
     */
    public const WATCH = 'sbp_link:watch';

    /** Кто-то нажимал «Оплатить» по СБП за последний час — выписка хотя бы раз в минуту, днём и ночью. */
    public const PRESSED = 'sbp_link:pressed';

    /** Сколько минут после «Оплатить» опрос страницы держит частую выписку: забытая вкладка не гоняет её сутками. */
    public const ARMED_MINUTES = 20;

    /** Нажали «Оплатить» по наклейке (`PayController::go`): частая выписка — на `ARMED_MINUTES`, минутная — на час. */
    public static function arm(PayLink $link): void
    {
        Cache::put(self::armedKey($link), true, now()->addMinutes(self::ARMED_MINUTES));
        Cache::put(self::PRESSED, true, now()->addHour());
        Cache::put(self::WATCH, true, 30);
    }

    /**
     * Опрос страницы QR: плательщик ждёт — метка на 30 с. Только в первые `ARMED_MINUTES` после «Оплатить»: дальше опрос
     * ничего не продлевает (вкладку забыли открытой, или ссылку дёргает чужой), оплату найдёт минутная или дневная выписка.
     */
    public static function watch(PayLink $link): void
    {
        if (Cache::has(self::armedKey($link))) {
            Cache::put(self::WATCH, true, 30);
        }
    }

    /** Ждут ли оплату по наклейке: на QR смотрят, «Оплатить» жали за час, или попытку завели за час. */
    public static function waiting(): bool
    {
        return Cache::has(self::WATCH) || Cache::has(self::PRESSED)
            || AcquiringPayment::where('provider', 'sbp_link')->where('status', 'pending')->where('created_at', '>', now()->subHour())->exists();
    }

    private static function armedKey(PayLink $link): string
    {
        return 'sbp_link:armed:'.$link->id;
    }

    public function name(): string
    {
        return 'sbp_link';
    }

    public function configured(): bool
    {
        return (bool) config('xcar.sbp_link.enabled') && filled(config('xcar.sbp_link.url'));
    }

    public function receipts(): bool
    {
        return false;
    }

    /**
     * Та же ссылка с той же суммой — та же попытка, пока она ждёт. На час меньше её жизни (`fetch` гасит её через `days`):
     * взятая за минуту до конца попытка гасла, пока человек платил, и оплата оставалась «без счёта» (03.12.2026).
     */
    public function freshMinutes(): int
    {
        return (int) config('xcar.sbp_link.days') * 24 * 60 - 60;
    }

    public function create(PayLink $link, float $amount, string $returnUrl, string $via = 'sbp'): Checkout
    {
        $kop = (int) round($amount * 100);
        $extra = self::extraKopecks($kop);
        $sum = $kop + $extra;
        $url = (string) config('xcar.sbp_link.url');
        if (config('xcar.sbp_link.prefill')) {
            $url .= '?'.http_build_query(['type' => '01', 'bank' => config('xcar.sbp_link.bank'), 'sum' => $sum, 'cur' => 'RUB']);
        }

        return new Checkout(
            id: 'sbp-'.$link->id.'-'.Str::lower(Str::random(10)),
            status: 'pending', amount: $sum / 100, income: null, method: 'sbp', url: $url, receipt: null,
            raw: ['metadata' => ['link' => (string) $link->id]], surcharge: $extra / 100,
        );
    }

    public function fetch(string $id): Checkout
    {
        $attempt = AcquiringPayment::where('external_id', $id)->firstOrFail();
        $tx = $attempt->payout_tx_id ? Transaction::find($attempt->payout_tx_id) : null;
        [$status, $reason] = match (true) {
            $tx !== null => ['succeeded', null],
            $attempt->created_at->lt(now()->subDays((int) config('xcar.sbp_link.days'))) => ['canceled', 'expired_on_confirmation'],
            default => ['pending', null],
        };

        return new Checkout(
            id: $id, status: $status, amount: $tx ? self::gross($tx) : $attempt->amount, income: $tx ? (float) $tx->amount : null,
            method: 'sbp', url: $attempt->confirmation_url, receipt: null,
            raw: ['metadata' => ['link' => (string) $attempt->link_id], 'tx' => $tx?->id], cancelReason: $reason,
        );
    }

    public function refund(AcquiringPayment $attempt, float $amount): array
    {
        throw ValidationException::withMessages(['refund' => 'Оплату по QR вернуть можно только переводом из СберБизнеса']);
    }

    public function fetchRefund(string $id): array
    {
        return ['id' => $id, 'status' => 'pending', 'payment_id' => ''];
    }

    /** Строка выписки — оплата по наклейке: зачисление Сбера с номером одного из наших мерчантов (`xcar.sbp_link.merchant`, СБП и SberPay). */
    public static function matches(Transaction $tx): bool
    {
        $merchants = array_filter(array_map('trim', explode(',', (string) config('xcar.sbp_link.merchant'))));

        return $tx->isIncoming() && $merchants !== []
            && preg_match('/Мерчант\s*№?\s*(?:'.implode('|', array_map(fn ($m) => preg_quote($m, '/'), $merchants)).')\b/u', (string) $tx->purpose) === 1;
    }

    /**
     * Сколько заплатил человек: Сбер зачисляет за вычетом комиссии и пишет её в назначении («Комиссия 0.07»). Комиссии
     * в строке мерчанта не нашлось — Сбер сменил формат, и попытки перестанут находиться: громко в лог.
     */
    public static function gross(Transaction $tx): float
    {
        if (preg_match('/комисси\w*(?:\s+банка)?\s*[:\-]?\s*(\d[\d\s\x{00A0}]*(?:[.,]\d{1,2})?)/iu', (string) $tx->purpose, $m)) {
            return round((float) $tx->amount + (float) str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $m[1]), 2);
        }
        if (self::matches($tx)) {
            Log::warning('sbp_link: в строке выписки '.$tx->id.' нет комиссии — «'.$tx->purpose.'»');
        }

        return round((float) $tx->amount, 2);
    }

    /** Когда заплатили: время операции из выписки (`operationDate`), без него — конец дня проводки. */
    public static function paidAt(Transaction $tx): Carbon
    {
        $at = data_get($tx->payload, 'operationDate');

        return $at ? Carbon::parse($at) : $tx->booked_at->copy()->endOfDay();
    }

    /** Копейки сверху, чтобы сумма не совпала с другой ждущей попыткой: иначе выписка не поймёт, чья оплата. */
    private static function extraKopecks(int $kop): int
    {
        $taken = AcquiringPayment::where('provider', 'sbp_link')->where('status', 'pending')
            ->where('created_at', '>', now()->subDays((int) config('xcar.sbp_link.days')))
            ->pluck('amount')->map(fn ($a) => (int) round($a * 100))->all();
        foreach (range(0, 99) as $extra) {
            if (! in_array($kop + $extra, $taken, true)) {
                return $extra;
            }
        }

        return 0;
    }
}
