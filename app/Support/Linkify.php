<?php

namespace App\Support;

use App\Mail\Extraction\Patterns;

/**
 * Текст сообщения в HTML: экранирование, а потом ссылки — адреса сайтов, телефоны и «№ 123»
 * (предложение). Единственное место, откуда текст чата попадает в разметку без {{ }}.
 */
final class Linkify
{
    /** Текст без разметки ссылок — для превью, тоста и пуша. */
    public static function plain(?string $text): string
    {
        return preg_replace('~\[([^\[\]]{1,80})\]\(/[\w/?=&#.-]*\)~u', '$1', (string) $text);
    }

    public static function html(?string $text): string
    {
        $html = e((string) $text);
        // Текст уже экранирован: кавычка после адреса — это &quot;, она в ссылку не входит.
        $html = preg_replace_callback('~(?<![\w/])(https?://(?:(?!&(?:quot|#039|lt|gt);)[^\s<])+?)(?=[.,;:!?)\]}»]*(?:\s|$|&(?:quot|#039|lt|gt);|<))~u', fn ($m) => '<a href="'.$m[1].'" target="_blank" rel="noopener">'.$m[1].'</a>', $html);
        // Почта — тем же окошком, что телефон (`tel.js`, 07.12.2026): адрес вне ссылки сайта (перед ним не «/», «=», «:»). Готовые
        // ссылки почты прячутся до разбора телефонов: цифры адреса («89161234567@mail.ru») номером не становятся.
        $mails = [];
        $html = preg_replace_callback('~(?<![\w.+\-/=:@%])[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)*\.[a-zа-яё]{2,}(?![\w@])~iu', function ($m) use (&$mails) {
            $mails[] = '<a href="mailto:'.$m[0].'">'.$m[0].'</a>';

            return "\x01".(count($mails) - 1)."\x01";
        }, $html);
        // Телефон — общей формой (`Patterns::PHONE`), номер для звонка — `Phone::normalize`.
        $html = preg_replace_callback('~(?<![\d\w+])'.Patterns::PHONE.'~u', fn ($m) => ($n = Phone::normalize($m[0])) ? '<a href="tel:+'.$n.'" class="nums">'.$m[0].'</a>' : $m[0], $html);
        $html = preg_replace_callback('~\x01(\d+)\x01~', fn ($m) => $mails[(int) $m[1]], $html);
        $html = preg_replace('~(?<![\w/])№\s?(\d{1,7})(?!\d)~u', '<a href="/offers/$1" class="nums">№&nbsp;$1</a>', $html);
        // [слова](/путь) — ссылка на свою страницу; пишет так только автоответ администрации (AutoReply).
        $html = preg_replace('~\[([^\[\]]{1,80})\]\((/[\w/?=&#.-]*)\)~u', '<a href="$2">$1</a>', $html);

        return $html;
    }
}
