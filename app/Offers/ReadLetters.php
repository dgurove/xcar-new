<?php

namespace App\Offers;

use App\Mail\Chains\NodeTitle;
use App\Mail\Message;
use App\Mail\Scope;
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
            // На разборе ничего, а ответ на письмо шага ещё не прочитан (`Position::stepReplyTodo`); прочитали — отметки `replied` нет, и письмо не
            // возвращается, пока задача ещё открыта.
            if ($mine->isEmpty() && ($last = SupplierLetters::stepReply($o))) {
                $letters = collect([$last]);
            }

            return $letters->map(fn (Message $m) => [$o, $m]);
        })->values();
    }

    /** Письмо, которое лента берёт: стоит на разборе или ответ поставщика без разбора. Карточка проверяет тем же, что собирает список. */
    public static function fits(Message $m, ?ReplyReview $review): bool
    {
        return $review !== null || SupplierLetters::isReply($m);
    }

    /**
     * Письмо ещё читать: разбора нет или он ждёт с темой «только прочитать»; закрыт — только если на нём всё ещё стоит шаг
     * (`SupplierLetters::stepReply`): «Прочитано» его отпустит, иначе задача висела бы вечно.
     */
    public static function unread(Message $m, ?ReplyReview $review, Offer $offer): bool
    {
        return match ($review?->state) {
            null => true,
            ReplyReview::PENDING => $review->topic()->justRead(),
            ReplyReview::DONE => ! ReplyReview::pending()->where('deal_id', $offer->deal->id)->exists() && SupplierLetters::stepReply($offer)?->id === $m->id,
            default => false,
        };
    }

    /**
     * @param Collection<int, Message> $letters письма к прочтению
     * @return array{offer: Offer, letters: Collection<int, Message>, topics: array<int, LetterTopic>, messages: Collection<int, Message>, open: list<int>, beside: list<int>, place: string}
     */
    public static function card(Offer $offer, Collection $letters, User $viewer): array
    {
        $reviews = ReplyReview::whereIn('message_id', $letters->pluck('id'))->get()->keyBy('message_id');
        $picked = LetterAnswer::pickedAt($offer, $offer->deal);
        // Те же письма, что в окне писем машины (`MailController::offerLetters`).
        $messages = Thread::ofCar($offer, $viewer)->with(['messages.account', 'messages.thread', 'messages.attachments', 'messages.addresses', 'messages.author'])
            ->get()->flatMap->messages->merge($letters)->unique('id')->sortBy(fn (Message $m) => $m->date_at?->getTimestamp() ?? 0)->values();
        // «Ч.2» — те же слова с другими файлами: письмо раскрыто вместе со своими частями, иначе видны одни файлы без текста.
        $parts = NodeTitle::continued($messages);
        $whole = $letters->map(fn (Message $m) => $parts[$m->id] ?? $m->id)->all();
        $open = $messages->filter(fn (Message $m) => in_array($parts[$m->id] ?? $m->id, $whole, true))->pluck('id')->all();
        $beside = $letters->flatMap(fn (Message $m) => self::beside($m, $messages))->unique()->values()->all();

        return [
            'offer' => $offer, 'letters' => $letters->sortByDesc('date_at')->values(), 'open' => $open, 'beside' => $beside,
            'topics' => $letters->mapWithKeys(fn (Message $m) => [$m->id => ($r = $reviews[$m->id] ?? null) ? $r->setRelation('message', $m)->setRelation('offer', $offer)->topic() : LetterTopic::of($m, $offer)])->all(),
            // Без раздела «Почта» — только сами письма и наши рядом: вся переписка закрыта, как окно писем.
            'messages' => $viewer->canCrmMail() ? $messages : $messages->whereIn('id', [...$open, ...$beside])->values(),
            'place' => implode(', ', array_filter([$offer->position(Track::Sale)?->stage?->name ?? $offer->crmPlace($viewer), $picked ? 'забрали '.Ago::day($picked) : null])),
        ];
    }

    /** Наше письмо до и после этого: той же ветки, нет — другой ветки продаж; письма парковки (storage@) — не наш вопрос. @return list<int> */
    private static function beside(Message $m, Collection $messages): array
    {
        $ours = $messages->filter(fn (Message $x) => $x->isOurs() && ! $x->isForwardedByStaff() && $x->account?->scope !== Scope::Park);
        $near = fn (Collection $side, string $end) => ($side->where('thread_id', $m->thread_id)->{$end}() ?? $side->{$end}())?->id;

        return array_values(array_filter([
            $near($ours->filter(fn (Message $x) => $x->date_at < $m->date_at), 'last'),
            $near($ours->filter(fn (Message $x) => $x->date_at > $m->date_at), 'first'),
        ]));
    }
}
