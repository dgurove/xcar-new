<?php

namespace App\Offers\Actions;

use App\Mail\Actions\StoreOutboxFile;
use App\Mail\Composer;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\Senders;
use App\Mail\Template;
use App\Offers\InterestLetter;
use App\Offers\LetterAnswer;
use App\Offers\Offer;
use App\Offers\ReplyReview;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Отправить» у готового ответа поставщику (27.12.2026, `LetterAnswer`): текст, что видел (и правил) сотрудник, ответом в ветку письма —
 * адресаты, копия и цитата как у «Ответить» (`Composer::reply`), вложения — по ключам, собирает сервер. Разбор закрывает само ушедшее письмо
 * (`Listeners\CloseReviews`): не ушло — письмо поставщика остаётся задачей. Второе нажатие второго письма не шлёт.
 */
final class AnswerLetter
{
    public function __construct(private Composer $composer, private StoreOutboxFile $outbox) {}

    /** @param list<string> $files ключи `LetterAnswer::$files` */
    public function __invoke(Offer $offer, Message $letter, User $by, string $text, array $files = []): Message
    {
        abort_unless($letter->direction === Direction::In && $letter->thread?->offer_id === $offer->id && $letter->account?->scope === Scope::Offers, 404);
        $account = Senders::pick($by, $letter->account, Scope::Offers);
        abort_unless($by->canEditDeals() && $account, 403);
        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withMessages(['answer' => 'Нужен текст ответа']);
        }
        if (InterestLetter::looksLike($text) && ($error = InterestLetter::blockError($offer))) {
            throw ValidationException::withMessages(['answer' => $error]);
        }
        $topic = ReplyReview::where('message_id', $letter->id)->with(['message.attachments', 'offer.vendor'])->first()?->topic();
        $answer = LetterAnswer::for($offer, $letter, $topic);
        $attached = $files ? $answer?->attach($this->outbox, $files) : [];
        if ($attached === null) {
            throw ValidationException::withMessages(['answer' => 'Документ не сформировался, нужно приложить его в письме']);
        }
        // Галку сняли, а текст остался готовый — «Паспорт во вложении» без паспорта (27.12.2026).
        if ($attached === [] && $answer?->files && preg_match('/во\s+вложени/iu', $text)) {
            throw ValidationException::withMessages(['answer' => 'В тексте «во вложении», а документ не отмечен']);
        }

        return DB::transaction(function () use ($letter, $account, $by, $text, $attached) {
            Message::whereKey($letter->id)->lockForUpdate()->first();
            if (LetterAnswer::sending($letter)) {
                throw ValidationException::withMessages(['answer' => 'Ответ на это письмо уже отправлен']);
            }
            $data = $this->composer->reply($letter->load(['account.replyAccount', 'addresses', 'thread.vendor']));
            if (blank($data['to'])) {
                throw ValidationException::withMessages(['answer' => 'Нет адреса поставщика, нужно написать вручную']);
            }
            $message = $this->composer->create($account, ['body' => Template::html($text), 'files' => $attached] + $data, $letter, $by, dispatch: false);
            DB::afterCommit(fn () => $this->composer->dispatch($message));

            return $message;
        });
    }
}
