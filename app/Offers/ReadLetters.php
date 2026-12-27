<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Twins;
use App\Tasks\Kind;
use App\Tasks\Task;
use App\Workflow\Track;
use Illuminate\Support\Collection;

/**
 * Лента «Прочитать письма» (27.12.2026, владелец: «чтение списком надо реально удобное, чтобы читать с возможностью перейти в полную ветку, а не
 * скипать не читая»): письма поставщиков, где от нас ничего не ждут (`LetterTopic::justRead`), — целиком, одно под другим, с тем, без чего их
 * не понять: на чём стоит машина и что мы писали до того. Стопка — `TaskController::stacks`, карточка — `x-task.letter-card`.
 */
final class ReadLetters
{
    /** Ключ стопки. */
    public const STACK = 'reply_read';

    /** Задача этой стопки: письмо поставщика по сделке, где только прочитать. */
    public static function is(Task $t): bool
    {
        return $t->kind === Kind::Reply && ! $t->snoozed() && (bool) LetterTopic::tryFrom(explode(':reply:', $t->key, 2)[1] ?? '')?->justRead();
    }

    /** @param Collection<int, Task> $tasks @return Collection<int, array<string, mixed>> письма карточками, новые сверху */
    public static function of(Collection $tasks): Collection
    {
        return self::letters($tasks)->map(fn (array $r) => self::card(...$r))->sortByDesc(fn (array $r) => $r['letter']->date_at)->values();
    }

    /** Письма ленты без карточек — ими и число у стопки. @param Collection<int, Task> $tasks @return Collection<int, array{0: Offer, 1: Message}> */
    public static function letters(Collection $tasks): Collection
    {
        $offers = Offer::with(['vendor', 'car', 'deal'])->whereIn('id', $tasks->filter(self::is(...))->pluck('offer_id'))->get()->filter(fn (Offer $o) => $o->deal !== null);
        $reviews = ReplyReview::pending()->whereIn('deal_id', $offers->pluck('deal.id'))->with(['message.attachments', 'offer.vendor'])->get()->filter(fn (ReplyReview $r) => $r->message !== null)->groupBy('deal_id');

        return $offers->flatMap(function (Offer $o) use ($reviews) {
            $mine = ($reviews[$o->deal->id] ?? collect())->sortByDesc(fn (ReplyReview $r) => $r->message->date_at)->unique(fn (ReplyReview $r) => Twins::key($r->message));
            $letters = $mine->filter(fn (ReplyReview $r) => $r->topic()->justRead())->pluck('message');
            // Разбора нет, а ответ на письмо шага ещё не прочитан (`Position::stepReplyTodo`); прочитали — отметки `replied` нет, и письмо не
            // возвращается, пока задача ещё открыта.
            if ($mine->isEmpty() && ($p = $o->position(Track::Sale)) && $p->letterStatus() === 'replied' && ($last = SupplierLetters::replies($o, $p->letterAt() ?? $p->entered_at)->first())) {
                $letters = collect([$last]);
            }

            return $letters->map(fn (Message $m) => [$o, $m]);
        })->values();
    }

    /** @return array{offer: Offer, deal: Deal, letter: Message, topic: LetterTopic, stage: ?string, picked: ?\Carbon\CarbonInterface, before: ?Message, after: ?Message} */
    public static function card(Offer $offer, Message $letter): array
    {
        $deal = $offer->deal;
        $review = ReplyReview::where('message_id', $letter->id)->first();
        $ours = fn () => Message::whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))->where('direction', Direction::Out);

        return [
            'offer' => $offer, 'deal' => $deal, 'letter' => $letter,
            'topic' => $review ? $review->setRelation('message', $letter)->setRelation('offer', $offer)->topic() : LetterTopic::of($letter, $offer),
            'stage' => $offer->position(Track::Sale)?->stage?->name, 'picked' => LetterAnswer::pickedAt($offer, $deal),
            'before' => $letter->date_at ? $ours()->where('date_at', '<', $letter->date_at)->latest('date_at')->first() : null,
            'after' => $letter->date_at ? $ours()->where('date_at', '>', $letter->date_at)->latest('date_at')->first() : null,
        ];
    }
}
