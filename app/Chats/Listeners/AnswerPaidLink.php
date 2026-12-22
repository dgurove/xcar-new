<?php

namespace App\Chats\Listeners;

use App\Billing\Events\PaidOnline;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Chats\Chat;
use App\Chats\Message;
use App\Garage\Car as GarageCar;
use App\Support\Money;

/**
 * Заплатили по ссылке — площадка всегда пишет об этом в чат машины, цитатой сообщения со ссылкой (22.12.2026, владелец: Макаров
 * оплатил подбор 403 000 ₽, а в чате тишина: ответ шёл, только если висел вопрос шага или напоминание). Деньги робот пишет один
 * раз, поэтому и сообщение одно; «Оплата получена» шага и просьбы оплатить при этом молчат (`StepAsk::systemReply`,
 * `RecordPayment`). Уведомление менеджеру — `MoneyNotice::paidOnline`, пуша чата нет (`ask`).
 */
final class AnswerPaidLink
{
    public function handle(PaidOnline $e): void
    {
        rescue(function () use ($e) {
            $invoice = $e->payment->invoice()->withoutGlobalScope('demo')->with(['deal.offer', 'deal.buyer'])->first();
            $garage = $invoice->deal ? null : GarageCar::ofInvoice($invoice);
            $offer = $invoice->deal?->offer ?? $garage?->offer;
            $manager = $invoice->deal?->buyer ?? $garage?->manager;
            if (! $offer || ! $manager) {
                return;
            }
            $chat = Chat::where('offer_id', $offer->id)->where('user_id', $manager->id)->whereNull('manager_id')->first()
                ?? ($offer->chatOpenFor($manager) ? app(OpenChat::class)($offer, $manager, greet: false) : null);
            if (! $chat || $chat->manager_id) {
                return;
            }
            $quote = Message::where('chat_id', $chat->id)->whereNull('deleted_at')->where('text', 'like', '%/pay/'.$e->link->code.'%')->max('seq');
            // Ход сделки (`act`), а не `answer`: заплатили часть — вопрос шага ещё открыт, и ответ на него (`StepAsk::answerOf`) впереди.
            app(PlatformMessage::class)($chat, 'Оплата по ссылке на '.Money::rub($e->payment->amount).' получена', ask: 'act', replyTo: $quote);
        }, report: true);
    }
}
