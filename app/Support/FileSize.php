<?php

namespace App\Support;

/**
 * Вес файла коротко (13.11.2026, владелец: «мне похер, 383.93 KB или 384 KB»): «812 Б», «384 КБ», «2,4 МБ» — без сотых,
 * с запятой и неразрывным пробелом. Пишется второй строкой под именем файла (`x-ui.file`); единицы — «КБ», «МБ», как в iOS (14.12.2026).
 */
final class FileSize
{
    public static function short(?int $bytes): string
    {
        if ($bytes === null || $bytes < 0) {
            return '';
        }

        return match (true) {
            $bytes >= 1048576 => str_replace('.', ',', (string) round($bytes / 1048576, 1))."\u{00A0}МБ",
            $bytes >= 1024 => round($bytes / 1024)."\u{00A0}КБ",
            default => $bytes."\u{00A0}Б",
        };
    }
}
