<?php

namespace App\Offers\Actions;

use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\OfferTabs;
use App\Offers\ReplyReview;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * «Прочитано» и «Вернуть» в ленте «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): закрывает ровно это письмо и его двойника, другие
 * письма машины читают отдельно. «Вернуть» — письмо снова на разборе; разбора не было (ответ на письмо шага) — заводится.
 */
final class ReadLetter
{
    public function __construct(private Disclose $disclose) {}

    public function __invoke(Deal $deal, Message $letter, User $by): void
    {
        $this->disclose->dismiss($deal, $by, $letter, exact: true);
        // Разбора не было (ответ на письмо шага) — закрытый: по нему карточка знает, что прочитано.
        ReplyReview::firstOrCreate(['message_id' => $letter->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::DONE, 'done_by' => $by->id, 'done_at' => now()]);
        ReplyReview::settleStep($deal) && Disclose::publish($deal);
        OfferTabs::forget();
    }

    public function back(Deal $deal, Message $letter): void
    {
        DB::transaction(function () use ($deal, $letter) {
            Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            ReplyReview::updateOrCreate(['message_id' => $letter->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING, 'done_at' => null, 'done_by' => null]);
        });
        Disclose::publish($deal);
        OfferTabs::forget();
    }
}
