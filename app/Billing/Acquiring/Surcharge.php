<?php

namespace App\Billing\Acquiring;

/**
 * Надбавка к оплате по ссылке, % сверх суммы счёта — на уплату комиссии (01.12.2026 ЮKassa 3,4 %, с 11.12.2026 — 3,5 %; 05.12.2026, владелец: карта
 * и SberPay через шлюз Сбера +2,9 % при его 2,81 %, СБП без надбавки). В счёт ложится сумма без неё, сама она — `surcharge`
 * попытки и второй позицией чека. С надбавкой платёж не выше лимита одного платежа: сверх — следующей ссылкой
 * (`EnsurePayLink` после оплаты). Плательщик видит итог выбранного способа на `/pay`.
 */
final class Surcharge
{
    /** Ставка, %: у способа `sbp` её нет; `card` — карта и SberPay шлюза Сбера; ЮKassa — своя на всё. */
    public static function rate(string $provider, string $via): float
    {
        return match (true) {
            $via === 'sbp' => 0.0,
            $provider === 'yookassa' => (float) config('xcar.yookassa.surcharge'),
            $provider === 'sber_ecom' => (float) config('xcar.sber_ecom.surcharge'),
            default => 0.0,
        };
    }

    /** Надбавка на эту сумму. */
    public static function of(float $amount, float $rate): float
    {
        return round($amount * $rate / 100, 2);
    }

    /** Часть счёта, которую можно заплатить одним платежом вместе с надбавкой. */
    public static function cap(float $amount, float $rate): float
    {
        return min($amount, floor((float) config('xcar.yookassa.max_amount') / (1 + $rate / 100) * 100) / 100);
    }

    /** Сколько спишут за эту сумму счёта: с лимитом и надбавкой — то, что на `/pay`. */
    public static function total(float $amount, float $rate): float
    {
        $base = self::cap($amount, $rate);

        return round($base + self::of($base, $rate), 2);
    }
}
