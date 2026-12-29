<?php

namespace App\Workflow\Actions;

use App\Mail\Message;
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
            throw ValidationException::withMessages(['exit' => 'Письмо этого шага уже отправлено или не нужно']);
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
            // Счёт или ответ поставщика после этого письма — шаг по ним сразу (11.12.2026, Prado: счёт пришёл раньше нажатия).
            ($deal = $offer->deal()->first()) && app(SyncSupplierStep::class)($deal);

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
        // Счёт или ответ поставщика уже пришли — шаг по ним сразу, как и после засчитанного письма.
        ($deal = $offer->deal()->first()) && app(SyncSupplierStep::class)($deal);

        return $position->fresh();
    }

    /**
     * Наше ушедшее письмо поставщику по этой машине после входа в шаг — самое новое: ящик продаж, не доп. запрос (как
     * `MarkSupplierLetter::sent`).
     */
    public static function sentSince(Position $position): ?Message
    {
        // Сотрудник сам говорит, что письмо было, — без проверки слов реквизитов (`strict: false`), остальное — общей дверью.
        return \App\Offers\SupplierLetters::stepLetter($position, strict: false);
    }
}
