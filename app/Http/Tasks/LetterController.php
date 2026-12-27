<?php

namespace App\Http\Tasks;

use App\Mail\Message;
use App\Offers\Actions\ReadLetter;
use App\Offers\Actions\SetLetterTopic;
use App\Offers\Deal;
use App\Offers\InsurerReplies;
use App\Offers\LetterTopic;
use App\Offers\ReadLetters;
use App\Offers\ReplyReview;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Лента «Прочитать письма» (27.12.2026, `Offers\ReadLetters`): карточка — свой фрейм, поэтому нажатие меняет только её, остальные письма
 * остаются на месте.
 */
final class LetterController
{
    public function card(Message $message)
    {
        [$deal] = self::deal($message);
        $review = ReplyReview::where('message_id', $message->id)->first();
        $topic = $review?->state === ReplyReview::PENDING ? $review->topic() : null;

        return view('tasks.letter', ['card' => ReadLetters::card($deal->offer, $message),
            // Прочитано — строкой с «Вернуть»; тему поправили на дело — строкой, кому ушло.
            'done' => match (true) {
                $review?->state === ReplyReview::DONE => 'Прочитано',
                $topic !== null && ! $topic->justRead() => 'Передано: '.mb_lcfirst($topic->task()),
                default => null,
            }]);
    }

    public function read(Request $request, Message $message, ReadLetter $read)
    {
        [$deal] = self::deal($message);
        $read($deal, $message, $request->user());

        return redirect('/tasks/letters/'.$message->id);
    }

    public function back(Message $message, ReadLetter $read)
    {
        [$deal] = self::deal($message);
        $read->back($deal, $message);

        return redirect('/tasks/letters/'.$message->id);
    }

    public function topic(Request $request, Message $message, SetLetterTopic $set)
    {
        [$deal] = self::deal($message);
        $data = $request->validate(['topic' => ['required', Rule::enum(LetterTopic::class)]]);
        $set($deal, $message, LetterTopic::from($data['topic']), $request->user());

        return redirect('/tasks/letters/'.$message->id);
    }

    /** «Прочитаны все» внизу ленты — те, что в ней стояли; пришедшие, пока читали, остаются. */
    public function all(Request $request, ReadLetter $read)
    {
        $data = $request->validate(['letters' => ['required', 'array', 'max:200'], 'letters.*' => ['integer']]);
        foreach (Message::with('thread.offer.deal')->whereIn('id', $data['letters'])->get() as $m) {
            $deal = $m->thread?->offer?->deal;
            // Закрыли по одному или тему поправили на дело — не трогаем.
            $review = ReplyReview::where('message_id', $m->id)->first();
            if (! $deal?->isActive() || ($review && ($review->state !== ReplyReview::PENDING || ! $review->topic()->justRead()))) {
                continue;
            }
            $read($deal->setRelation('offer', $m->thread->offer), $m, $request->user());
        }

        // Ответ — тому же фрейму: лента без прочитанных (`TaskController::index`).
        return back();
    }

    /** @return array{0: Deal} сделка письма: только входящее письмо поставщика по идущей сделке */
    private static function deal(Message $message): array
    {
        $offer = $message->load(['attachments', 'thread.offer.vendor', 'thread.offer.car'])->thread?->offer;
        // Письмо на разборе — поставщика, хоть адрес и наш: сотрудник переслал его из личной почты.
        $known = ReplyReview::where('message_id', $message->id)->exists() || (! $message->isOurs() && ! InsurerReplies::announces($message));
        abort_unless($offer?->deal?->isActive() && $known, 404);

        return [$offer->deal->setRelation('offer', $offer)];
    }
}
