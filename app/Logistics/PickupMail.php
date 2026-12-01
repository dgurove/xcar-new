<?php

namespace App\Logistics;

use App\Logistics\Actions\NoteSupplierLetter;
use App\Logistics\Actions\OpenPickup;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Offers\InsurerReplies;
use App\Offers\Offer;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Письмо поставщика о вывозе — дело логистики (01.12.2026, владелец по 696962 Совкомбанка: «ждёт звонка» пришло на почту, а в
 * логистике его не видно; «это же заявка на вывоз, она сразу туда должна попадать»). Своими словами поставщик пишет о передаче
 * машины: «готовы к передаче», «ждёт звонка», «по вопросам вывоза свяжитесь с …», «можно забирать». Такое письмо по машине с
 * живым вывозом отмечает его (`NoteSupplierLetter`): дело «Поставщик написал» первой вкладкой логистики и «Вывоза» CRM, плашка в
 * окне вывоза, пуш ведущим логистику. Вывоза нет, а сделка идёт и машина у владельца — вывоз заводится (`OpenPickup`, и снова
 * открывает отменённый). Отказ («неактуально», «реализовано») — не о вывозе. Гаснет: «Прочитано», наш ответ в ту же ветку,
 * машину забрали или вывоз отменили (`Transport::supplierWrote`).
 */
final class PickupMail
{
    /** О передаче машины своими словами. Телефон один — не повод: он в подписи у каждого. */
    public const WORDS = '/(?:жд[её]т\s+(?:вашего\s+)?звонка|жд[её]м\s+(?:вашего\s+)?звонка|готов\p{L}*\s+(?:к\s+)?(?:передач|переда[тв]ь|отда[тв]ь)|к\s+передаче\s+готов|(?<!\p{L})вывоз\p{L}*|вывез\p{L}*|забра[тв]ь\s+(?:тс|авто|машин|транспорт)|можно\s+забирать|передач\p{L}*\s+(?:тс|авто|машин|транспорт)|связаться\s+с\s+(?:нашим\s+)?представител|контактн\p{L}*\s+лиц\p{L}*\s+(?:для|по)\s+(?:вывоз|передач))/iu';

    /** Письмо поставщика (не наше, не автоответ) о передаче машины. */
    public static function concerns(Message $message): bool
    {
        if ($message->direction !== Direction::In || $message->account?->scope !== Scope::Offers || ! $message->isFromVendor() || $message->isAutomatic()) {
            return false;
        }
        $words = InsurerReplies::own($message);

        return $words !== '' && preg_match(self::WORDS, $words) === 1 && ! InsurerReplies::declines($message);
    }

    /** Разбор письма по машине (`Mail\OnMessage`): о вывозе — отметить вывоз, а нет его у идущей сделки — завести. */
    public static function onLetter(Offer $offer, Message $message): void
    {
        if (! self::concerns($message)) {
            return;
        }
        try {
            $t = Transport::openFor($offer);
            $opened = false;
            if (! $t && $offer->deal?->isActive() && ! OpenPickup::blocker($offer)) {
                $t = app(OpenPickup::class)($offer);
                $opened = true;
            }
            // Письмо, которым вывоз и завёлся (Совкомбанк: «готов к передаче ТС» первым письмом, `pickup_on_arrival`), — уже
            // «Без исполнителя», второй раз делом не встаёт.
            if ($t && ! $opened && $t->created_at && $message->date_at?->lte($t->created_at->copy()->addMinutes(10))) {
                return;
            }
            if ($t && in_array($t->state, Transport::WROTE_STATES, true)) {
                app(NoteSupplierLetter::class)($t, $message);
            }
        } catch (Throwable $e) {
            Log::warning('pickup-mail: '.$e->getMessage(), ['offer' => $offer->id, 'message' => $message->id]);
        }
    }

    /** Наше письмо в ветку, где ждёт письмо поставщика о вывозе, — ответили: дело гаснет. */
    public static function answered(Message $message): void
    {
        if ($message->direction !== Direction::Out || ! $message->thread_id) {
            return;
        }
        Transport::query()->supplierWrote()
            ->whereIn('supplier_wrote_message_id', Message::where('thread_id', $message->thread_id)->select('id'))
            ->get()->each(fn (Transport $t) => app(NoteSupplierLetter::class)->settle($t, null, 'answered'));
    }
}
