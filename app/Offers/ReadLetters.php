<?php

namespace App\Offers;

use App\Mail\Message;
use App\Mail\Thread;
use App\Mail\Twins;
use App\Support\Ago;
use App\Tasks\Kind;
use App\Tasks\Task;
use App\Users\User;
use App\Workflow\Track;
use Illuminate\Support\Collection;

/**
 * Лента «Прочитать письма» (27.12.2026, владелец: «чтение списком надо реально удобное, чтобы читать с возможностью перейти в полную ветку, а не
 * скипать не читая»): письма поставщиков, где от нас ничего не ждут (`LetterTopic::justRead`). Карточка — машина, вид — модулями почты: тема,
 * капсула и вся переписка цепочкой (`x-mail.chain` с `read`). Стопка — `TaskController::stacks`, карточка — `x-task.letter-card`.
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

    /** Машины ленты, свежее письмо сверху. @param Collection<int, Task> $tasks @return Collection<int, array{offer: Offer, letters: Collection<int, Message>}> */
    public static function of(Collection $tasks): Collection
    {
        return self::letters($tasks)->groupBy(fn (array $r) => $r[0]->id)->map(fn (Collection $g) => ['offer' => $g[0][0], 'letters' => $g->pluck(1)->sortByDesc('date_at')->values()])
            ->sortByDesc(fn (array $c) => $c['letters'][0]->date_at)->values();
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

    /**
     * @param Collection<int, Message> $letters письма к прочтению
     * @return array{offer: Offer, letters: Collection<int, Message>, topics: array<int, LetterTopic>, messages: Collection<int, Message>, place: string}
     */
    public static function card(Offer $offer, Collection $letters, User $viewer): array
    {
        $reviews = ReplyReview::whereIn('message_id', $letters->pluck('id'))->get()->keyBy('message_id');
        $picked = LetterAnswer::pickedAt($offer, $offer->deal);

        return [
            'offer' => $offer, 'letters' => $letters->sortByDesc('date_at')->values(),
            'topics' => $letters->mapWithKeys(fn (Message $m) => [$m->id => ($r = $reviews[$m->id] ?? null) ? $r->setRelation('message', $m)->setRelation('offer', $offer)->topic() : LetterTopic::of($m, $offer)])->all(),
            // Те же письма, что в окне писем машины (`MailController::offerLetters`).
            'messages' => Thread::ofCar($offer, $viewer)->with(['messages.account', 'messages.thread', 'messages.attachments', 'messages.addresses', 'messages.author'])
                ->get()->flatMap->messages->merge($letters)->unique('id')->values(),
            'place' => implode(', ', array_filter([$offer->position(Track::Sale)?->stage?->name ?? $offer->crmPlace($viewer), $picked ? 'забрали '.Ago::day($picked) : null])),
        ];
    }
}
