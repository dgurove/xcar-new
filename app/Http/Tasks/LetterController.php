<?php

namespace App\Http\Tasks;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\ReadLetter;
use App\Offers\Actions\SetLetterTopic;
use App\Offers\LetterTopic;
use App\Offers\Offer;
use App\Offers\ReadLetters;
use App\Offers\ReplyReview;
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
        $left = $letters->filter(fn (Message $m) => ReadLetters::unread($m, $reviews[$m->id] ?? null, $offer));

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
        self::close($offer, $letters, $request, $read);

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
        $offers = Offer::with('deal')->whereIn('id', Thread::whereIn('id', Message::whereIn('id', $data['letters'])->select('thread_id'))->select('offer_id'))->get();
        foreach ($offers->filter(fn (Offer $o) => $o->deal !== null) as $offer) {
            self::close($offer, self::of($offer, $data['letters']), $request, $read);
        }

        // Ответ — тому же фрейму: лента без прочитанных (`TaskController::index`).
        return back();
    }

    /** Закрыли раньше или тему поправили на дело — не трогаем. @param Collection<int, Message> $letters */
    private static function close(Offer $offer, Collection $letters, Request $request, ReadLetter $read): void
    {
        foreach ($letters as $m) {
            if (ReadLetters::unread($m, ReplyReview::where('message_id', $m->id)->first(), $offer)) {
                $read($offer->deal, $m, $request->user());
            }
        }
    }

    private static function to(Offer $offer, Collection $letters)
    {
        return redirect('/tasks/letters/'.$offer->number.'?letters='.$letters->pluck('id')->implode(','));
    }

    /** @return Collection<int, Message> письма карточки — из адреса */
    private static function letters(Request $request, Offer $offer): Collection
    {
        abort_unless($offer->deal !== null && is_string($ids = $request->query('letters')), 404);
        $letters = self::of($offer, array_filter(array_map(intval(...), explode(',', $ids))));
        abort_if($letters->isEmpty(), 404);

        return $letters;
    }

    /** Из этих писем — те, что лента берёт у этой машины, новые первыми. @param array<int, int> $ids @return Collection<int, Message> */
    private static function of(Offer $offer, array $ids): Collection
    {
        $offer->deal->setRelation('offer', $offer);
        $letters = Message::with(['account', 'attachments', 'thread'])->whereIn('id', $ids)->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))->orderByDesc('date_at')->get();
        $reviews = ReplyReview::whereIn('message_id', $letters->pluck('id'))->get()->keyBy('message_id');

        return $letters->filter(fn (Message $m) => ReadLetters::fits($m, $reviews[$m->id] ?? null))->each(fn (Message $m) => $m->thread->setRelation('offer', $offer))->values();
    }
}
