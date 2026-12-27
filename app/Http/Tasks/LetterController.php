<?php

namespace App\Http\Tasks;

use App\Mail\Message;
use App\Offers\Actions\ReadLetter;
use App\Offers\Actions\SetLetterTopic;
use App\Offers\InsurerReplies;
use App\Offers\LetterTopic;
use App\Offers\Offer;
use App\Offers\ReadLetters;
use App\Offers\ReplyReview;
use App\Workflow\Track;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Лента «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): карточка машины — свой фрейм, поэтому нажатие меняет только её, остальные
 * остаются на месте. Какие письма в карточке — в адресе (`letters=12,15`): пришедшее, пока читали, само не закроется.
 */
final class LetterController
{
    public function card(Request $request, Offer $offer)
    {
        $letters = self::letters($request, $offer);
        $reviews = ReplyReview::whereIn('message_id', $letters->pluck('id'))->get()->keyBy('message_id');
        $moved = $reviews->filter(fn (ReplyReview $r) => $r->state !== ReplyReview::DONE && ! $r->topic()->justRead());
        $left = $letters->filter(fn (Message $m) => self::unread($reviews[$m->id] ?? null, $offer));

        return view('tasks.letter', ['card' => ReadLetters::card($offer, $left->isEmpty() ? $letters : $left, $request->user()),
            // Прочитано — капсулой с «Вернуть»; тему поправили на дело — капсулой, что передано.
            'done' => match (true) {
                $left->isNotEmpty() => null,
                $moved->isNotEmpty() => 'Передано: '.mb_lcfirst($moved->first()->topic()->task()),
                default => 'Прочитано',
            }]);
    }

    public function read(Request $request, Offer $offer, ReadLetter $read)
    {
        $letters = self::letters($request, $offer);
        self::close($letters, $request, $read);

        return self::to($offer, $letters);
    }

    public function back(Request $request, Offer $offer, ReadLetter $read)
    {
        $letters = self::letters($request, $offer);
        $letters->each(fn (Message $m) => $read->back($offer->deal, $m));

        return self::to($offer, $letters);
    }

    public function topic(Request $request, Offer $offer, SetLetterTopic $set)
    {
        $letters = self::letters($request, $offer);
        $data = $request->validate(['topic' => ['required', Rule::enum(LetterTopic::class)], 'message' => ['required', Rule::in($letters->pluck('id'))]]);
        $set($offer->deal, $letters->firstWhere('id', (int) $data['message']), LetterTopic::from($data['topic']), $request->user());

        return self::to($offer, $letters);
    }

    /** «Прочитаны все» внизу ленты — те, что в ней стояли; пришедшие, пока читали, остаются. */
    public function all(Request $request, ReadLetter $read)
    {
        $data = $request->validate(['letters' => ['required', 'array', 'max:200'], 'letters.*' => ['integer']]);
        self::close(Message::with('thread.offer.deal')->whereIn('id', $data['letters'])->get()->filter(fn (Message $m) => $m->thread?->offer?->deal?->isActive()), $request, $read);

        // Ответ — тому же фрейму: лента без прочитанных (`TaskController::index`).
        return back();
    }

    /** Закрыли раньше или тему поправили на дело — не трогаем. @param Collection<int, Message> $letters */
    private static function close(Collection $letters, Request $request, ReadLetter $read): void
    {
        foreach ($letters as $m) {
            if (self::unread(ReplyReview::where('message_id', $m->id)->first(), $m->thread->offer)) {
                $read($m->thread->offer->deal->setRelation('offer', $m->thread->offer), $m, $request->user());
            }
        }
    }

    /**
     * Ещё читать: разбора нет или он ждёт с темой «только прочитать». Закрыт, а шаг всё ещё «ответили» и других писем на разборе нет (закрыли
     * до 27.12.2026, когда шаг не отпускался) — тоже: «Прочитано» отпустит шаг, иначе задача висела бы вечно.
     */
    private static function unread(?ReplyReview $review, Offer $offer): bool
    {
        return match ($review?->state) {
            null => true,
            ReplyReview::PENDING => $review->topic()->justRead(),
            ReplyReview::DONE => $offer->position(Track::Sale)?->letterStatus() === 'replied' && ! ReplyReview::pending()->where('deal_id', $offer->deal->id)->exists(),
            default => false,
        };
    }

    private static function to(Offer $offer, Collection $letters)
    {
        return redirect('/tasks/letters/'.$offer->number.'?letters='.$letters->pluck('id')->implode(','));
    }

    /** @return Collection<int, Message> письма карточки: входящие письма поставщика по идущей сделке этой машины */
    private static function letters(Request $request, Offer $offer): Collection
    {
        abort_unless($offer->deal?->isActive(), 404);
        $ids = array_filter(array_map(intval(...), explode(',', (string) $request->query('letters'))));
        $letters = Message::with(['attachments', 'thread'])->whereIn('id', $ids)->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))->orderByDesc('date_at')->get()
            // Письмо на разборе — поставщика, хоть адрес и наш: сотрудник переслал его из личной почты.
            ->filter(fn (Message $m) => ReplyReview::where('message_id', $m->id)->exists() || (! $m->isOurs() && ! InsurerReplies::announces($m)))->values();
        abort_if($letters->isEmpty(), 404);
        $offer->deal->setRelation('offer', $offer);
        $letters->each(fn (Message $m) => $m->thread->setRelation('offer', $offer));

        return $letters;
    }
}
