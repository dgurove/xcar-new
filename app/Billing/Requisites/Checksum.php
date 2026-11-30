<?php

namespace App\Billing\Requisites;

/**
 * Контрольные цифры реквизитов (30.11.2026, распознавание карточки организации): ИНН, ОГРН, ОГРНИП, расчётный и корр. счёт по
 * БИК. OCR путает похожие цифры, а ключ это ловит: несошедшееся число не пишется в поле, одна перепутанная цифра чинится
 * (`repair`), если подходит ровно один вариант.
 */
final class Checksum
{
    /** Какие цифры OCR путает между собой (снимки карточек, RapidOCR). */
    private const CONFUSED = [
        '0' => '869', '1' => '74', '2' => '7', '3' => '858', '4' => '19', '5' => '638', '6' => '508', '7' => '12', '8' => '03659', '9' => '048',
    ];

    public static function inn(string $v): bool
    {
        if (preg_match('/^\d{10}$/', $v)) {
            return self::weigh($v, [2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === (int) $v[9];
        }
        if (preg_match('/^\d{12}$/', $v)) {
            return self::weigh($v, [7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === (int) $v[10]
                && self::weigh($v, [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === (int) $v[11];
        }

        return false;
    }

    /** ОГРН (13) и ОГРНИП (15). */
    public static function ogrn(string $v): bool
    {
        return match (true) {
            (bool) preg_match('/^\d{13}$/', $v) => (int) substr($v, 0, 12) % 11 % 10 === (int) $v[12],
            (bool) preg_match('/^\d{15}$/', $v) => (int) substr($v, 0, 14) % 13 % 10 === (int) $v[14],
            default => false,
        };
    }

    public static function bik(string $v): bool
    {
        return (bool) preg_match('/^04\d{7}$/', $v);
    }

    public static function kpp(string $v): bool
    {
        return (bool) preg_match('/^\d{4}[\dA-Z]{2}\d{3}$/', $v);
    }

    /** Расчётный счёт сходится с БИК: ключ по трём последним цифрам БИК и счёту. */
    public static function account(string $account, string $bik): bool
    {
        return self::bik($bik) && preg_match('/^\d{20}$/', $account) && self::key(substr($bik, -3).$account);
    }

    /** Корр. счёт сходится с БИК: ключ по «0» и 5–6 цифрам БИК. */
    public static function corr(string $corr, string $bik): bool
    {
        return self::bik($bik) && preg_match('/^301\d{17}$/', $corr) && self::key('0'.substr($bik, 4, 2).$corr);
    }

    /**
     * Одна перепутанная цифра: подходит ровно один вариант — он; ни одного или несколько — null (лучше пусто, чем чужой номер).
     *
     * @param  callable(string): bool  $valid
     */
    public static function repair(string $v, callable $valid): ?string
    {
        if ($valid($v)) {
            return $v;
        }
        $found = [];
        for ($i = 0, $n = strlen($v); $i < $n; $i++) {
            foreach (str_split(self::CONFUSED[$v[$i]] ?? '') as $d) {
                $try = substr_replace($v, $d, $i, 1);
                if ($valid($try)) {
                    $found[$try] = true;
                }
            }
        }

        return count($found) === 1 ? array_key_first($found) : null;
    }

    private static function weigh(string $v, array $weights): int
    {
        $sum = 0;
        foreach ($weights as $i => $w) {
            $sum += (int) $v[$i] * $w;
        }

        return $sum;
    }

    private static function key(string $digits): bool
    {
        $w = [7, 1, 3];
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $sum += (int) $d * $w[$i % 3] % 10;
        }

        return $sum % 10 === 0;
    }
}
