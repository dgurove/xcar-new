<?php

namespace App\Offers;

use App\Mail\Message;
use App\Notifications\DealEventNotice;
use App\Notifications\Notify;

/**
 * Поставщик отказал, а потом снова отдаёт машину (27.12.2026, Lada Granta 917590/2026: 11.12 сняли по отказу собственника, 23.12 Совкомбанк
 * написал «готова к передаче ТС» с телефоном — письмо легло к отменённой машине, и четыре дня его никто не видел). Сама машина не
 * возвращается: сделку, менеджера и вывоз поднимает «Восстановить» (`RestoreDeclined`), решает человек. Здесь — громко сказать тем, кто
 * ведёт сделки, и строка в «Истории». Зовёт `OnMessage`, одно письмо — один раз.
 */
final class SupplierBack
{
    /** Снова отдаёт: готова, можно забирать, снова актуально. «Принято», «спасибо», «вывоз не нужен» — не оно. */
    private const WORDS = '/готов\p{L}*\s+(?:к\s+)?(?:передач|переда[тв]ь|отда[тв]ь)|можно\s+забирать|(?:снова|опять|вновь)\s+актуал|передумал\p{L}*[^.!?\n]{0,40}(?:отда|прода|переда)|жд[её]т\s+(?:вашего\s+)?звонка/iu';

    public static function onLetter(Offer $offer, Message $message): bool
    {
        if (! self::says($offer, $message)) {
            return false;
        }
        $offer->log(OfferEventType::Note, null, ['text' => ($offer->vendor?->name ?? 'Поставщик').' снова отдаёт ТС после отказа', 'letter' => $message->id]);
        Notify::toDeals(DealEventNotice::supplierBack($offer, InsurerReplies::words($message)));

        return true;
    }

    public static function says(Offer $offer, Message $message): bool
    {
        $closed = in_array($offer->state, [OfferState::Cancelled, OfferState::Archived], true) ? $offer->declinedDeal?->closed_at : null;

        return $closed && $message->date_at?->gt($closed) && SupplierLetters::isReply($message) && ! InsurerReplies::declines($message)
            && preg_match(self::WORDS, InsurerReplies::own($message)) === 1;
    }
}
