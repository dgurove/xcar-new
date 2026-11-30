<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Template;
use App\Mail\Thread;
use App\Vendors\DealFormat;
use App\Workflow\Position;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Support\Carbon;

/**
 * Напомнить поставщику (30.11.2026, владелец: «в „Ждём поставщика“ → „Ждём счёт“ не хватает кнопки „Напомнить поставщику“ — мы же
 * отправили реквизиты», «каждый рабочий день в 12:00 автоматически», «так же с подтверждением оплаты — долбить, пока не
 * подтвердят»). Одна дверь: на каком шаге и что просим. Шаг ждёт поставщика, наше письмо шага ушло, а ответа нет
 * (`Position::letterStatus` `sent`): «Письмо с реквизитами» — счёт, «Подтверждение оплаты» — подтвердить оплату. Пишет
 * `Actions\NudgeSupplier`, само — `offers:nudge-suppliers` по рабочим дням в 12:00.
 */
final class SupplierNudge
{
    /** Шаг → что просим. */
    public const STAGES = ['Письмо с реквизитами' => 'invoice', 'Подтверждение оплаты' => 'payment'];

    /** Что просим — в «Историю» и переспрос кнопки. */
    public const ASKS = ['invoice' => 'Просьба отправить счёт', 'payment' => 'Просьба подтвердить оплату'];

    /** Что напоминать на этом шаге; нечего — null. */
    public static function kindOf(?Position $position): ?string
    {
        $kind = self::STAGES[$position?->stage?->name ?? ''] ?? null;
        if (! $kind || $position->track !== Track::Sale || $position->waitsFor() !== WaitsFor::Supplier || $position->letterStatus() !== 'sent') {
            return null;
        }
        // Оптом (Каркаде) поставщик отвечает списком — по одной машине не напоминаем.
        return $position->offer?->vendor?->deal_format === DealFormat::Wholesale ? null : $kind;
    }

    public static function template(string $kind): Template
    {
        return $kind === 'payment' ? Template::askPaymentConfirm() : Template::askInvoice();
    }

    /** Когда напоминали на этом шаге в последний раз (запись «Истории» с `nudge`). */
    public static function lastAt(Position $position): ?Carbon
    {
        $at = $position->offer?->events()->where('type', OfferEventType::Note)->whereNotNull('payload->nudge')
            ->where('created_at', '>=', $position->entered_at ?? now()->subYear())->max('created_at');

        return $at ? Carbon::parse($at) : null;
    }

    /** Сегодня поставщику по этой машине уже писали (письмо шага, напоминание, руками) — само не напоминаем. */
    public static function wroteToday(Offer $offer): bool
    {
        $threads = Thread::where('offer_id', $offer->id)->pluck('id');

        return $threads->isNotEmpty() && Message::whereIn('thread_id', $threads)->where('direction', Direction::Out)
            ->where('date_at', '>=', now()->startOfDay())->exists();
    }
}
