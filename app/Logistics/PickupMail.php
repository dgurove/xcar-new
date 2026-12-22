<?php

namespace App\Logistics;

use App\Logistics\Actions\NoteSupplierLetter;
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
 * окне вывоза, пуш ведущим логистику. Вывоз письмо не заводит (01.12.2026, прогон по письмам за две недели: «ДКП подготовлен…
 * ВЫВОЗ ТС согласовать со стоянкой» Альфы у каждой сделки — вывоз там решают после оплаты). Не о вывозе: отказ («неактуально»,
 * «реализовано») и приглашение к оценке («клиент торопится с передачей ТС»). Гаснет: «Прочитано», наш ответ в ту же ветку,
 * машину забрали или вывоз отменили (`Transport::supplierWrote`).
 */
final class PickupMail
{
    /** О передаче машины своими словами. Телефон один — не повод: он в подписи у каждого. */
    public const WORDS = '/(?:жд[её]т\s+(?:вашего\s+)?звонка|жд[её]м\s+(?:вашего\s+)?звонка|готов\p{L}*\s+(?:к\s+)?(?:передач|переда[тв]ь|отда[тв]ь)|к\s+передаче\s+готов|(?<!\p{L})вывоз\p{L}*|вывез\p{L}*|забра[тв]ь\s+(?:тс|авто|машин|транспорт)|можно\s+забирать|передач\p{L}*\s+(?:тс|авто|машин|транспорт)|связаться\s+с\s+(?:нашим\s+)?представител|контактн\p{L}*\s+лиц\p{L}*\s+(?:для|по)\s+(?:вывоз|передач))/iu';

    /** Новое предложение, а не наш вывоз: «Предлагаем принять участие в оценке ТС… клиент торопится с передачей ТС». */
    public const NOT_PICKUP = InsurerReplies::ANNOUNCES;

    /** Письмо поставщика (не наше, не автоответ) о передаче машины. */
    public static function concerns(Message $message): bool
    {
        if ($message->direction !== Direction::In || $message->account?->scope !== Scope::Offers || ! $message->isFromVendor() || $message->isAutomatic()) {
            return false;
        }
        $words = InsurerReplies::own($message);

        return $words !== '' && preg_match(self::WORDS, $words) === 1 && preg_match(self::NOT_PICKUP, $words) !== 1 && ! InsurerReplies::declines($message);
    }

    /** Разбор письма по машине (`Mail\OnMessage`): о вывозе — отметить открытый вывоз. `quiet` — без пуша (разбор прошлых писем). */
    public static function onLetter(Offer $offer, Message $message, bool $quiet = false): ?Transport
    {
        if (! self::concerns($message)) {
            return null;
        }
        try {
            $t = Transport::openFor($offer);
            // Письмо, которым вывоз и завёлся (Совкомбанк: «готов к передаче ТС» первым письмом, `pickup_on_arrival`), — уже
            // «Без исполнителя», второй раз делом не встаёт.
            if (! $t || ($t->created_at && $message->date_at?->lte($t->created_at->copy()->addMinutes(10)))) {
                return null;
            }
            if (in_array($t->state, Transport::WROTE_STATES, true) && ! ($t->supplier_wrote_message_id && $t->supplierLetter?->date_at?->gte($message->date_at))) {
                app(NoteSupplierLetter::class)($t, $message, $quiet);

                return $t;
            }
        } catch (Throwable $e) {
            Log::warning('pickup-mail: '.$e->getMessage(), ['offer' => $offer->id, 'message' => $message->id]);
        }

        return null;
    }

    /**
     * «А это вывезли?», «Когда вывезут?» — ответ по факту (22.12.2026: Совкомбанк спрашивает так по десятку машин, ответ сотрудник искал
     * в «Вывозе»): забрали — когда, день назначен — какой. Факта нет — null: обещать нечего. Встаёт черновиком в поле ответа, уходит
     * только «Отправить».
     */
    public static function answer(Offer $offer, Message $message): ?string
    {
        $words = InsurerReplies::own($message);
        if (! str_contains($words, '?') || preg_match('/(?<!\p{L})(?:вывез|вывоз|забрал|забер[её]|заб[еи]ра)\p{L}*/iu', $words) !== 1) {
            return null;
        }
        $t = Transport::where('car_id', $offer->car_id)->where('origin', 'sale')->where('kind', TransportKind::Pickup)
            ->where('state', '!=', TransportState::Cancelled)->latest('id')->first();
        $day = fn ($at) => $at->copy()->setTimezone('Europe/Moscow')->format('d.m');

        return match (true) {
            $t?->picked_at !== null => 'Добрый день! Автомобиль вывезли '.$day($t->picked_at).'.',
            (bool) $t?->pickup_at?->isFuture() => 'Добрый день! Вывоз назначен на '.$day($t->pickup_at).'.',
            default => null,
        };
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
