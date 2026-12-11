<?php

namespace App\Support;

/**
 * Формат чисел в наших xlsx — по-русски: «4 500,00», а не «4,500.00» (11.12.2026, владелец: «везде форматирование числовых
 * значений поменял»). Код формата в файле неизменный (`#,##0.00`), разделители берёт программа, которая открывает файл;
 * метка языка `[$-419]` («русский») заставляет LibreOffice и Numbers ставить пробел и запятую и там, где они на английском
 * (Excel берёт разделители у системы, на русской — и так «4 500,00»). Даты не трогаются — у них свой вид «dd.mm.yyyy».
 */
final class XlsxNumber
{
    public const LANG = '[$-419]';

    public const MONEY = self::LANG.'#,##0.00';

    public const INT = self::LANG.'#,##0';

    /** Числовой формат — с меткой русского языка; общий, дата, текст и уже помеченный — как есть. */
    public static function ru(string $code): string
    {
        if ($code === '' || $code === 'General' || $code === '@' || str_contains($code, '[$') || preg_match('/[dmyhsдмгчс]/iu', preg_replace('/"[^"]*"/', '', $code))) {
            return $code;
        }

        return self::LANG.$code;
    }
}
