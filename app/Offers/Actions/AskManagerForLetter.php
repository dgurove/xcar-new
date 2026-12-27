<?php

namespace App\Offers\Actions;

use App\Mail\Message;
use App\Offers\Deal;
use App\Offers\LetterAnswer;
use App\Offers\LetterTopic;
use App\Offers\ReplyReview;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Запросить у менеджера» под письмом поставщика (27.12.2026, `LetterAnswer::$ask`): просят паспорт или подписанный договор, а их нет, —
 * просьба менеджеру в чат, письмо ждёт его (`ReplyReview::ASKED`). Разбора у письма нет или он закрыт, а ответ шага ещё ждёт
 * (`Position::stepReplyTodo`), — разбор заводится: иначе письмо пропало бы из дел, а вернуть его было бы нечему.
 */
final class AskManagerForLetter
{
    public function __invoke(Deal $deal, Message $letter, User $by): void
    {
        DB::transaction(function () use ($deal, $letter, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $own = ReplyReview::with(['message.attachments', 'offer.vendor'])->where('message_id', $letter->id)->first();
            if ($own?->state === ReplyReview::ASKED) {
                throw ValidationException::withMessages(['answer' => 'Уже спросили, ждём ответа менеджера']);
            }
            $topic = $own?->topic() ?? LetterTopic::of($letter, $deal->offer);
            $what = LetterAnswer::for($deal->offer, $letter, $topic)?->ask;
            if (! $what) {
                throw ValidationException::withMessages(['answer' => 'Запрашивать уже нечего, документ в сделке']);
            }
            $own = ReplyReview::updateOrCreate(['message_id' => $letter->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING, 'done_at' => null, 'done_by' => null]);
            $what === 'buyer' ? app(AskBuyer::class)->nudge($deal, $by) : NudgeSignedContract::run($deal, $by);
            $same = ReplyReview::pending()->where('deal_id', $deal->id)->with(['message.attachments', 'offer.vendor'])->get()
                ->filter(fn (ReplyReview $r) => $r->id === $own->id || ($r->message && $r->topic() === $topic));
            ReplyReview::ask($same->values(), $by);
            ReplyReview::hold($deal);
        });
        Disclose::publish($deal);
    }
}
