<?php

namespace App\Telegram;

use App\Offers\Offer;
use Illuminate\Support\HtmlString;

/**
 * Строки сообщений Telegram про машину (решение владельца 30.09.2026): машина — в заголовке, дальше VIN, потом суть
 * (деньги, срок, что сделать), последней строкой #номер — хештег, по нему в чате находятся все сообщения одной машины.
 * VIN — в <code>: моноширинный и копируется касанием; e() и Blade пропускают HtmlString как есть, остальное экранируют.
 */
final class Text
{
    /** @return list<string|HtmlString> VIN, середина, #номер; пустые строки выпадают */
    public static function lines(?Offer $offer, ?string ...$middle): array
    {
        return array_values(array_filter([
            $offer ? self::vin($offer) : null,
            ...$middle,
            $offer?->number ? self::tag($offer) : null,
        ], fn ($l) => $l !== null && $l !== ''));
    }

    public static function vin(Offer $offer): ?HtmlString
    {
        return $offer->vin ? new HtmlString('VIN <code>'.e($offer->vin).'</code>') : null;
    }

    /**
     * Чем машину узнают в вывозе и на парковке (24.11.2026, менеджер про «Вывоз не нужен: Howo T5G, 2024» — «какой из? их два»):
     * госномер, VIN, сотруднику ещё номер убытка. Исполнителю вендора и убытка не даём — как в окне вывоза.
     */
    public static function codes(?string $plate, ?string $vin, ?string $ref = null): ?HtmlString
    {
        $parts = array_filter([
            $plate ? e($plate) : null,
            $vin ? 'VIN <code>'.e($vin).'</code>' : null,
            $ref ? 'убыток <code>'.e($ref).'</code>' : null,
        ]);

        return $parts ? new HtmlString(implode(', ', $parts)) : null;
    }

    public static function tag(Offer $offer): string
    {
        return '#'.$offer->number;
    }

    /**
     * Сотруднику — номер убытка вместо нашего #номера (06.12.2026, владелец: «модераторам и админам номер убытка полезнее, чем
     * внутренний»; менеджерам — никогда). Строка `#номер` из `tag` меняется на убыток в <code> (касание копирует, поиск Telegram его
     * находит); убытка нет — #номер как был. Кому — `staff`.
     *
     * @param  list<mixed>  $lines
     * @return list<mixed>
     */
    public static function forStaff(array $lines): array
    {
        return array_map(function ($l) {
            if (! is_string($l) || ! preg_match('/^#(\d+)$/', $l, $m)) {
                return $l;
            }
            $ref = Offer::where('number', $m[1])->first()?->claim_ref;

            return $ref ? new HtmlString('<code>'.e($ref).'</code>') : $l;
        }, $lines);
    }

    /**
     * Последний вид сообщения перед отправкой (11.12.2026, владелец: «двоеточие — это нейрослоп», «убрать вин, убрать слово
     * „Убыток“»): машина из заголовка «Можно забирать: Hyundai Tucson, 2019» уходит своей строкой (стык — двоеточие, запятая,
     * «по» — срезается), сотруднику — без VIN и без слова «убыток» у номера (он и так в `<code>`). Менеджеру VIN остаётся.
     *
     * @param  array{title: string, lines: list<mixed>}  $message
     * @return array{title: string, lines: list<mixed>}
     */
    public static function tidy(array $message, ?string $car, bool $staff, bool $ownWords = false): array
    {
        $title = (string) $message['title'];
        $lines = array_values(array_filter($message['lines'] ?? [], fn ($l) => $l !== null && $l !== ''));
        if ($car !== null && $car !== '') {
            $rest = str_contains($title, $car) ? \App\Notifications\Notice::without($title, $car) : $title;
            if ($rest !== '') {
                $title = $rest;
                // Машина — первой строкой, если строки её ещё не называют (у письма она после «Кому»).
                collect($lines)->contains(fn ($l) => str_contains((string) $l, $car)) || array_unshift($lines, $car);
            }
        }
        if ($staff) {
            // VIN и в свободном тексте (тема письма «… (Н308СО799 / WBA8T51060CE74751)», 11.12.2026) — `withoutVin`.
            $title = $ownWords ? $title : self::withoutVin($title);
            $lines = array_values(array_filter(array_map(function ($l) use ($ownWords) {
                if (! $l instanceof HtmlString) {
                    return $ownWords ? $l : self::withoutVin((string) $l);
                }
                $html = (string) preg_replace(['/VIN <code>[^<]*<\/code>(,\s*)?/u', '/(^|\s)[Уу]быток (?=<code>)/u', '/^[,\s]+|[,\s]+$/u'], ['', '$1', ''], (string) $l);
                $html = self::withoutVin($html);

                return mb_trim($html) === '' ? null : new HtmlString(mb_trim($html));
            }, $lines), fn ($l) => $l !== null && $l !== ''));
        }

        return ['title' => $title, 'lines' => $lines] + $message;
    }

    /**
     * Текст без VIN — сотрудникам (11.12.2026, владелец: VIN в уведомлениях сотрудникам не пишем, «у сотрудников везде»): 17 знаков
     * VIN (без I, O, Q, с цифрой и буквой, любым регистром) со словом «VIN» перед ним и своим разделителем: «(Н308СО799 / WBA…)» →
     * «(Н308СО799)», «VIN: X, пробег» → «пробег», «(X)» — целиком. Остальной текст не трогается; теги, кроме `<code>`, — тоже
     * (VIN в адресе ссылки не режем).
     */
    public static function withoutVin(?string $text): string
    {
        $text = (string) $text;
        $vin = '(?<![A-Z0-9])(?=[A-HJ-NPR-Z0-9]{17}(?![A-Z0-9]))(?=[A-HJ-NPR-Z0-9]{0,16}\d)(?=[A-HJ-NPR-Z0-9]{0,16}[A-HJ-NPR-Z])[A-HJ-NPR-Z0-9]{17}';
        $v = '(?:VIN:?[ \t]*)?(?:<code>[ \t]*)?'.$vin.'(?:[ \t]*<\/code>)?';
        $tags = [];
        $safe = (string) preg_replace_callback('/<(?!\/?code>)[^>]*>/u', function ($m) use (&$tags) {
            $tags[] = $m[0];

            return "\x00".(count($tags) - 1)."\x00";
        }, $text);
        // Строка из одного VIN — вместе с переводом строки: пустой строки на её месте не остаётся.
        $out = (string) preg_replace(['/^[ \t]*'.$v.'[ \t]*(?:\r?\n|$)/imu', '/[ \t]*\([ \t]*'.$v.'[ \t]*\)/iu', '/[ \t]*[\/,][ \t]*'.$v.'/iu', '/'.$v.'[ \t]*[\/,][ \t]*/iu', '/[ \t]*'.$v.'/iu'], '', $safe);
        if ($out === $safe) {
            return $text;
        }

        return trim((string) preg_replace_callback('/\x00(\d+)\x00/', fn ($m) => $tags[(int) $m[1]], $out));
    }

    /** Админ или модератор CRM: им номер убытка в Telegram. Менеджер без этих ролей — нет. */
    public static function staff(\App\Users\User $user): bool
    {
        return $user->isAdmin() || $user->isModerator();
    }
}
