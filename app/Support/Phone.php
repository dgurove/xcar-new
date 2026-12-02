<?php

namespace App\Support;

final class Phone
{
    /** «+7 (900) 123-45-67», «8 900 1234567», «9001234567» → «79001234567». Не телефон → null. */
    public static function normalize(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);

        if (strlen($digits) === 10) {
            $digits = '7'.$digits;
        } elseif (strlen($digits) === 11 && $digits[0] === '8') {
            $digits[0] = '7';
        }

        return preg_match('/^7\d{10}$/', $digits) ? $digits : null;
    }

    public static function format(?string $normalized): string
    {
        if (! $normalized || strlen($normalized) !== 11) {
            return (string) $normalized;
        }

        return sprintf('+7 %s %s-%s-%s',
            substr($normalized, 1, 3), substr($normalized, 4, 3), substr($normalized, 7, 2), substr($normalized, 9, 2));
    }

    /**
     * Номера списком (02.12.2026, поле `x-ui.phones`): строка «+7 916 123-45-67, 8 903 …» или массив → номера РФ
     * нормализованными («79161234567»), прочие (иностранный, с добавочным) — как ввели; без пустых и повторов. Разделители —
     * запятая, «;», «/», перевод строки (как у поля).
     *
     * @return list<string>
     */
    public static function list(string|array|null $raw): array
    {
        $parts = is_array($raw) ? $raw : preg_split('/[,;\/\n]+/u', (string) $raw);
        $out = [];
        foreach ($parts as $part) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $part));
            if (! preg_match('/\d/', $text)) {
                continue;
            }
            $number = self::normalize($text) ?? $text;
            $out[$number] = $number;
        }

        return array_values($out);
    }

    /** Номер для показа: РФ — «+7 916 123-45-67», прочий — как есть. */
    public static function show(?string $raw): string
    {
        $normalized = self::normalize($raw);

        return $normalized ? self::format($normalized) : trim((string) $raw);
    }

    /** Похоже на телефон: номер РФ или 5–15 цифр (как `sane` у `phones_controller`). */
    public static function sane(?string $raw): bool
    {
        $digits = strlen((string) preg_replace('/\D+/', '', (string) $raw));

        return self::normalize($raw) !== null || ($digits >= 5 && $digits <= 15);
    }

    public static function looksLikePhone(string $login): bool
    {
        return (bool) preg_match('/^[\d\s()+\-]{7,}$/', trim($login));
    }
}
