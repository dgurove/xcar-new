<?php

namespace App\Workflow\Actions;

use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SendState;
use App\Offers\ExtraRequest;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use App\Workflow\Position;
use App\Workflow\Track;
use Illuminate\Validation\ValidationException;

/**
 * Письмо шага — без письма (10.11.2026, начальник: «чтобы не сразу окно черновика открывало, а спрашивало — писать, закрыть
 * шаг без письма или отмена»): поставщику сообщили сами (телефон, своя почта, мессенджер). Шаг — как после отправленного
 * письма: ход поставщику, срок от сейчас; в шаге «сообщили сами», в «Истории» — строка. Ответ поставщика нажимают как обычно.
 *
 * «Реквизиты уже отправлены» (10.12.2026, владелец по Prado 8392/046/02875/26: Алина ответила Альфе «паспорт для счета во
 * вложении» руками, шаг письма не узнал и висел, хотя Альфа уже прислала счёт): наше письмо поставщику с этого шага уже ушло
 * (`sentSince`) — засчитывается оно, с его временем (счёт после него — счёт шага, `Disclose::stepExit`); нет — как «сообщили сами».
 */
final class SkipLetter
{
    public function __invoke(Offer $offer, User $by, bool $credit = false): Position
    {
        $position = $offer->position(Track::Sale);
        if (! $position || ! in_array($position->letterStatus(), ['unsent', 'failed', 'bounced'], true)) {
            throw ValidationException::withMessages(['exit' => 'Письмо этого шага уже не ждёт']);
        }
        if ($credit && ($letter = self::sentSince($position))) {
            $at = $letter->sent_at ?? $letter->date_at;
            $payload = array_diff_key($position->payload ?? [], array_flip(['letter_failed', 'letter_bounced', 'letter_by_hand']));
            $position->update([
                'waits_for' => null,
                'deadline_at' => $position->stage->deadlineFor($offer, $at->copy()),
                'reminded_at' => null,
                'overdue_at' => null,
                'payload' => [...$payload, 'letter_id' => $letter->id, 'letter_at' => $at->toIso8601String()],
            ]);
            $offer->log(OfferEventType::SupplierLetter, $by, ['letter' => $letter->id, 'template_id' => $position->stage->template_id, 'credited' => true]);
            self::answeredSince($offer, $at);

            return $position->fresh();
        }
        $payload = array_diff_key($position->payload ?? [], array_flip(['letter_failed', 'letter_bounced', 'letter_id']));
        $position->update([
            'waits_for' => null,
            'deadline_at' => $position->stage->deadlineFor($offer, now()),
            'reminded_at' => null,
            'overdue_at' => null,
            'payload' => [...$payload, 'letter_at' => now()->toIso8601String(), 'letter_by_hand' => true],
        ]);
        // Шаблон шага — в отметке (25.11.2026): переприём и откат находят её, как письмо (`MarkSupplierLetter::byHand`).
        $offer->log(OfferEventType::Note, $by, ['text' => 'Поставщику сообщили не письмом: «'.$position->stage->name.'»', 'by_hand_template' => $position->stage->template_id]);
        // Документы поставщику (Совкомбанк) — ответа не будет: шаг проходит сам.
        \App\Offers\Actions\PassSupplierDocs::after($offer, $by);

        return $position;
    }

    /**
     * Засчитали письмо задним числом, а поставщик после него уже ответил (11.12.2026, Prado 8392/046/02875/26: счёт пришёл в 09:57,
     * «Реквизиты уже отправлены» нажали в 11:19 — шаг встал «ждём поставщика», и напоминание просило счёт, который уже был):
     * счёт проходит шаг, как пришедший сейчас (`OnInsurerReply::invoiceArrived`), любой другой ответ — ход наш (`mark`).
     */
    private static function answeredSince(Offer $offer, \Illuminate\Support\Carbon $at): void
    {
        $deal = $offer->deal()->first();
        if (! $deal?->isActive()) {
            return;
        }
        $replies = Message::where('direction', Direction::In)->where('date_at', '>', $at)
            ->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))
            ->orderByDesc('date_at')->with(['attachments', 'account'])->get()
            ->filter(fn (Message $m) => $m->isFromVendor() && ! $m->isAutomatic());
        if ($replies->isEmpty()) {
            return;
        }
        $listener = app(\App\Offers\Listeners\OnInsurerReply::class);
        foreach ($replies as $m) {
            if ($listener->invoiceArrived($deal->fresh(['offer.vendor']), $m)) {
                return;
            }
        }
        \App\Offers\Listeners\OnInsurerReply::mark($deal->fresh(['offer']), $replies->first());
    }

    /**
     * Наше ушедшее письмо поставщику по этой машине после входа в шаг — самое новое: ящик продаж, не доп. запрос (как
     * `MarkSupplierLetter::sent`).
     */
    public static function sentSince(Position $position): ?Message
    {
        return Message::query()
            ->where('direction', Direction::Out)
            ->where(fn ($q) => $q->where('send_state', SendState::Sent)->orWhereNull('send_state'))
            ->whereHas('thread', fn ($q) => $q->where('offer_id', $position->offer_id))
            ->whereHas('account', fn ($q) => $q->where('scope', Scope::Offers))
            ->where('date_at', '>', $position->entered_at)
            ->orderByDesc('date_at')
            ->get()
            ->first(fn (Message $m) => ! ExtraRequest::only($m->requests));
    }
}
