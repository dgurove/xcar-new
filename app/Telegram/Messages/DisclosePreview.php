<?php

namespace App\Telegram\Messages;

use App\Offers\DiscloseDraft;

/**
 * Предпросмотр «Показать менеджеру» в Telegram (11.12.2026, `Telegram\LetterShow`, `UpdateHandler::show`): кому, машина, что уйдёт
 * сообщением (строки подписания и текст), какие файлы, шаг; «Отправить / Изменить текст / Отмена». После отправки — итог без кнопок.
 */
final class DisclosePreview
{
    /** Telegram — до 4096 знаков на сообщение: длинный текст в предпросмотре режется, менеджеру уходит целиком. */
    private const SHOWN = 3000;

    public function __construct(private DiscloseDraft $draft) {}

    /**
     * `$done` — строка итога («Андрей Кузнецов 11.12 14:25»): тогда заголовок — «Показано менеджеру …»; `$shown` false — показа не
     * было (письмо разобрали в CRM): «Не показано менеджеру …».
     */
    public function text(?string $done = null, bool $shown = true): string
    {
        $d = $this->draft->loadMissing(['deal.offer', 'deal.buyer', 'step']);
        $who = $d->deal->buyer?->shortName() ?? 'менеджеру';
        $title = match (true) {
            $done === null => 'Показать менеджеру '.$who.'?',
            $shown => 'Показано менеджеру '.$who,
            default => 'Не показано менеджеру '.$who,
        };
        $words = trim(implode("\n", [...($d->lines ?? []), ...(trim((string) $d->text) !== '' ? [trim((string) $d->text)] : [])]));
        $shown = mb_strlen($words) > self::SHOWN ? mb_substr($words, 0, self::SHOWN).'…' : $words;
        $out = ['<b>'.e($title).'</b>', e($d->deal->offer->titleWithYear())];
        $out[] = $shown !== '' ? '<blockquote expandable>'.e($shown).'</blockquote>' : 'Без сообщения';
        foreach ($d->show ?? [] as $item) {
            $out[] = e($item['label']);
        }
        $d->step && $out[] = e('Шаг «'.$d->step->label.'»');
        $done !== null && $out[] = "\n".e($done);

        return implode("\n", $out);
    }

    public function keyboard(): array
    {
        $id = $this->draft->id;

        return [
            [['text' => 'Отправить', 'callback_data' => "disclose:{$id}:send"]],
            [['text' => 'Изменить текст', 'callback_data' => "disclose:{$id}:edit"], ['text' => 'Отмена', 'callback_data' => "disclose:{$id}:no"]],
        ];
    }
}
