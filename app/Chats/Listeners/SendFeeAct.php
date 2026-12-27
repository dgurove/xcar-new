<?php

namespace App\Chats\Listeners;

use App\Billing\Documents\FeeActPdf;
use App\Billing\Events\PaymentRecorded;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Support\Money;

/**
 * Счёт-договор за подбор оплачен целиком — в чат сделки «Оплата получена» и акт об оказании услуг файлом (27.12.2026). «Оплата
 * получена» шага и просьбы оплатить тогда молчат (`StepAsk::paidApart`, `RecordPayment`), пуша нет (`ask`).
 */
final class SendFeeAct
{
    public function handle(PaymentRecorded $e): void
    {
        rescue(function () use ($e) {
            $invoice = $e->invoice->fresh(['deal.offer', 'deal.buyer', 'party']);
            $deal = $invoice?->deal;
            if (! $invoice?->hasFeeAct() || ! $deal?->offer || ! $deal->buyer || ! $deal->offer->chatOpenFor($deal->buyer)) {
                return;
            }
            $chat = app(OpenChat::class)($deal->offer, $deal->buyer, greet: false);
            // Записанную оплату поправили (`updatePayment`: гасится и пишется заново) — акт уже в чате, в сделке он всегда свежий.
            if ($chat->messages()->whereNull('deleted_at')->whereHas('files', fn ($q) => $q->where('name', FeeActPdf::fileName($invoice)))->exists()) {
                return;
            }
            // Акт не собрался — «Оплата получена» всё равно уходит: кроме неё, об оплате менеджеру здесь не пишет никто.
            $act = rescue(fn () => app(FeeActPdf::class)->render($invoice), null, true);
            app(PlatformMessage::class)($chat, 'Оплата получена: '.Money::rub($invoice->paid), ask: 'act',
                media: $act ? [['name' => FeeActPdf::fileName($invoice), 'body' => $act]] : []);
        }, report: true);
    }
}
