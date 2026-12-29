<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use App\Support\ShowMemo;

/**
 * Зачем менеджеру контакт из письма — осмотр или получение (16.12.2026, владелец по Z691/046/06684/26: Альфа на доп. запрос ответила
 * «по осмотру прошу связываться со мной», а бот предлагал показать «Контакт для получения» — «это контакт для осмотра, ответ на доп.
 * запрос»). Одна дверь для подписи пункта (окно «Что видит менеджер», бот) и первой строки сообщения в чат.
 *
 * Осмотр: письмо говорит об осмотре и не о получении; либо по машине просили согласовать осмотр, а шаг продажи ещё не получение и не
 * связь перед ним (`Stage::handsStep`). Иначе — получение, как было.
 */
final class ContactPurpose
{
    public const INSPECTION = 'осмотра';

    public const PICKUP = 'получения';

    public static function of(Deal $deal, ?Message $letter = null): string
    {
        if ($letter) {
            $text = mb_strtolower($letter->ownText());
            $inspect = preg_match('/осмотр|осмотре/u', $text) === 1;
            $pickup = preg_match('/забир|забрать|вывоз|получени|выдач|отгруз/u', $text) === 1;
            if ($inspect !== $pickup) {
                return $inspect ? self::INSPECTION : self::PICKUP;
            }
        }
        $stage = $deal->offer?->stage();
        if (! $stage || $stage->handsStep() || $deal->offer->pickedUp()) {
            return self::PICKUP;
        }

        return self::inspectionAsked($deal) ? self::INSPECTION : self::PICKUP;
    }

    /** «Контакт для осмотра» / «Контакт для получения». */
    public static function label(Deal $deal, ?Message $letter = null): string
    {
        return 'Контакт для '.self::of($deal, $letter);
    }

    /** Первая строка сообщения менеджеру: «Контакт для осмотра ТС». */
    public static function lead(Deal $deal, ?Message $letter = null): string
    {
        return self::label($deal, $letter).' ТС';
    }

    /** По машине просили согласовать осмотр: наше письмо с такой галкой доп. запроса. */
    private static function inspectionAsked(Deal $deal): bool
    {
        return ShowMemo::get('inspection-asked:'.$deal->offer_id, fn () => Message::where('direction', Direction::Out)->whereNotNull('requests')
            ->whereHas('thread', fn ($q) => $q->where('offer_id', $deal->offer_id))
            ->get(['requests'])
            ->contains(fn (Message $m) => preg_match('/осмотр/u', mb_strtolower(implode(' ', (array) ($m->requests['names'] ?? [])).' '.($m->requests['text'] ?? ''))) === 1));
    }
}
