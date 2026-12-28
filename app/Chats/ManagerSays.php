<?php

namespace App\Chats;

use App\Chats\Actions\OpenChat;
use App\Chats\Events\ChatMessagePosted;
use App\Garage\Car;
use App\Offers\Offer;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Ход сделки в чате (03.12.2026, владелец: «чтобы от их лица отправлялось не только когда в чате нажимают, но и когда в сделке;
 * по итогу весь ход сделки будет в чате»): действие менеджера по сделке — его сообщением в чате машины с ним. Одна дверь для
 * ответов на шаг (`StepAsk::answer`) и действий без шага (доп. запрос, новая цена, покупатель, подписание, вывоз, «Напомнить
 * через…», гараж). Метка `ask`: `answer` — ответ на вопрос с кнопками (цитатой, `reply_to`), `act` — прочее; пуша о них нет
 * (`Notify::chat`): о событиях сделки свои уведомления. Тот же текст того же автора за 2 минуты — пропуск (двойное нажатие,
 * два пути одного действия). После коммита: номер — под замком чата.
 */
final class ManagerSays
{
    public const KINDS = ['answer', 'act'];

    /**
     * @param  iterable<Media|array{name: string, body: string, mime?: string}>  $media
     * @param  ?User  $holder  чей чат, когда пишет не он сам: сотрудник «За менеджера: …» — в чат менеджера
     * @param  bool  $again  тот же текст снова — не повтор, если отвечает на другое сообщение: в разговоре о цене менеджер называет ту
     *                       же цену второй раз (`TalkPrice`, 28.12.2026)
     */
    public static function post(Offer $offer, User $manager, string $text, ?Message $quote = null, iterable $media = [], ?User $holder = null, bool $again = false): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        $media = is_array($media) ? $media : iterator_to_array($media, false);
        $holder ??= $manager;
        DB::afterCommit(function () use ($offer, $manager, $text, $quote, $media, $holder, $again) {
            $offer = $offer->fresh();
            if (! $offer || ! $offer->chatOpenFor($holder)) {
                return;
            }
            $chat = $quote?->chat ?? app(OpenChat::class)($offer, $holder, greet: false);
            $twin = Message::where('chat_id', $chat->id)->where('author_id', $manager->id)->whereIn('ask', self::KINDS)
                ->where('text', $text)->where('created_at', '>=', now()->subMinutes(2))
                ->when($again && $quote, fn ($q) => $q->where('reply_to', $quote->seq))->latest('id')->first();
            if ($twin) {
                // То же сказано действием без цитаты («Автомобиль забрал» гаража раньше ответа на шаг, 12.12.2026: ответ терялся,
                // под вопросом висела галка) — оно и становится ответом на вопрос.
                if ($quote && $quote->chat_id === $chat->id && $twin->ask === 'act' && $twin->reply_to === null) {
                    $twin->update(['ask' => 'answer', 'reply_to' => $quote->seq]);
                    \App\Chats\Events\ChatMessageChanged::dispatch($twin->load('chat'));
                }

                return;
            }
            $kind = $chat->isCounterpart($manager) ? AuthorKind::Staff : AuthorKind::Participant;
            $message = DB::transaction(function () use ($chat, $manager, $text, $quote, $media, $kind) {
                $chat = Chat::whereKey($chat->id)->lockForUpdate()->firstOrFail();
                $seq = $chat->messages_count + 1;
                $message = $chat->messages()->create(['seq' => $seq, 'author_id' => $manager->id, 'author_kind' => $kind, 'text' => $text,
                    'reply_to' => $quote && $quote->chat_id === $chat->id ? $quote->seq : null, 'ask' => $quote ? 'answer' : 'act']);
                ChatFiles::copy($message, $media);
                $mine = $kind === AuthorKind::Participant;
                $chat->update(['messages_count' => $seq, 'last_message_at' => now(),
                    'unread_for_user' => $mine ? 0 : $chat->unread_for_user + 1,
                    'unread_for_staff' => $mine ? $chat->unread_for_staff + 1 : 0,
                    $mine ? 'read_seq_user' : 'read_seq_staff' => $seq]);

                return $message;
            });
            ChatMessagePosted::dispatch($message->load('chat.offer', 'chat.user', 'chat.manager', 'files'));
        });
    }

    /** Действует сам держатель (менеджер, покупатель с гаражом), а не сотрудник за него: только тогда — его сообщением. */
    public static function own(User $by): bool
    {
        return ! $by->canEditDeals();
    }

    /** Гараж (03.12.2026, владелец выбрал и гараж): действие держателя по машине — его сообщением в её чате. */
    public static function garage(Car $car, ?User $by, string $text): void
    {
        if ($by && self::own($by) && ($offer = $car->offer()->first())) {
            self::post($offer, $by, $text);
        }
    }

    /** Сообщение — ход сделки (ответ на шаг или действие), а не переписка. */
    public static function is(Message $message): bool
    {
        return in_array($message->ask, self::KINDS, true);
    }
}
