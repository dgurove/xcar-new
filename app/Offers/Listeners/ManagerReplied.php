<?php

namespace App\Offers\Listeners;

use App\Chats\Events\ChatMessagePosted;
use App\Offers\Actions\Disclose;
use App\Offers\Deal;
use App\Offers\OfferTabs;
use App\Offers\ReplyReview;

/**
 * Менеджер написал в чат сделки, а у него вопрос поставщика (27.12.2026, `ReplyReview::ASKED`), — письмо снова у сотрудника: ответить
 * поставщику, слова менеджера рядом. Ответ кнопкой шага — тоже его сообщение (`ManagerSays`); «Напомните в …» — не ответ.
 */
final class ManagerReplied
{
    public function handle(ChatMessagePosted $e): void
    {
        $m = $e->message;
        $offer = $m->chat?->offer_id;
        if (! $offer || ! $m->author_id || str_starts_with((string) $m->text, 'Напомните ')) {
            return;
        }
        $deal = Deal::with('offer')->where('offer_id', $offer)->active()->where('buyer_id', $m->author_id)->first();
        if ($deal && ReplyReview::back($deal)) {
            Disclose::publish($deal);
            OfferTabs::forget();
        }
    }
}
