<?php

namespace App\Support;

/**
 * Файл, у которого имя и тип врут, а перед содержимым мусор (21.12.2026: страховая прислала JPEG-фото именем «IMG_9091.WEBP»,
 * типом application/octet-stream и с «\r\n» перед первым байтом — в CRM «Документ не открылся»). Если после нескольких
 * пробелов и переводов строк стоит подпись известного формата — мусор срезается, расширение и тип ставятся по содержимому.
 * Не узнали — всё как было. Одна дверь: почта (`Mail\Parts`), документы машины из писем (`Offers\LetterFiles`), разовая
 * починка (`files:repair-bytes`).
 */
final class FileBytes
{
    /** Сколько ведущих пробельных байтов готовы срезать: больше — уже не «мусор отправителя», а чужой формат. */
    private const SLACK = 16;

    /** @return array{bytes: string, name: string, mime: string, fixed: bool} */
    public static function repair(string $bytes, string $name, ?string $mime): array
    {
        $mime = $mime ?: 'application/octet-stream';
        $skip = strspn($bytes, " \t\r\n", 0, self::SLACK + 1);
        if ($skip > self::SLACK || ! ($kind = self::kind(substr($bytes, $skip, 16)))) {
            return ['bytes' => $bytes, 'name' => $name, 'mime' => $mime, 'fixed' => false];
        }
        [$type, $ext] = $kind;
        $clean = $skip ? substr($bytes, $skip) : $bytes;
        $base = pathinfo($name, PATHINFO_FILENAME);
        $current = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $same = in_array($current, self::EXTS[$ext], true);
        $fixedName = $same || $base === '' ? $name : "{$base}.{$ext}";
        $fixed = $skip > 0 || $mime !== $type || $fixedName !== $name;

        return ['bytes' => $clean, 'name' => $fixedName, 'mime' => $fixed ? $type : $mime, 'fixed' => $fixed];
    }

    /** Ведущий мусор есть и за ним известный формат — без чтения всего файла (для разовой починки). */
    public static function suspicious(string $head): bool
    {
        $skip = strspn($head, " \t\r\n", 0, self::SLACK + 1);

        return $skip > 0 && $skip <= self::SLACK && self::kind(substr($head, $skip, 16)) !== null;
    }

    /** Расширения, которые считаются «тем же типом». */
    private const EXTS = [
        'jpg' => ['jpg', 'jpeg', 'jfif'],
        'png' => ['png'],
        'gif' => ['gif'],
        'webp' => ['webp'],
        'heic' => ['heic', 'heif'],
        'pdf' => ['pdf'],
    ];

    /** @return array{0: string, 1: string}|null [mime, расширение] по первым байтам */
    private static function kind(string $head): ?array
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => ['image/jpeg', 'jpg'],
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => ['image/png', 'png'],
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => ['image/gif', 'gif'],
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => ['image/webp', 'webp'],
            substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heis'], true) => ['image/heic', 'heic'],
            str_starts_with($head, '%PDF-') => ['application/pdf', 'pdf'],
            default => null,
        };
    }
}
