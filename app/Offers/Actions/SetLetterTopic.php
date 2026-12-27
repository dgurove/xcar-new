<?php

namespace App\Offers\Actions;

use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\LetterTopic;
use App\Offers\OfferEventType;
use App\Offers\ReplyReview;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * «Это про другое…» (27.12.2026, `LetterTopic`): правило ошиблось в письме — сотрудник называет тему, задача уходит тому, кто её делает.
 * Письма шага без разбора («Спасибо» и прочее) заводят его здесь: тему держать негде. Чужие поправки — в `letters:topics`: по ним правят
 * правила.
 */
final class SetLetterTopic
{
    public function __invoke(Deal $deal, Message $message, LetterTopic $topic, User $by): void
    {
        DB::transaction(function () use ($deal, $message, $topic, $by) {
            Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $review = ReplyReview::firstOrNew(['message_id' => $message->id]);
            $was = $review->exists ? $review->setRelation('message', $message)->topic() : LetterTopic::of($message, $deal->offer);
            $review->fill(['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING, 'topic' => $topic->value, 'topic_by' => $by->id, 'done_at' => null, 'done_by' => null, 'asked_at' => null, 'back_at' => null])->save();
            $was !== $topic && $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Письмо поставщика: «'.$was->short().'» → «'.$topic->short().'»', 'letter' => $message->id]);
        });
        Disclose::publish($deal);
    }
}
