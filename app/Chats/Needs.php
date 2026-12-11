<?php

namespace App\Chats;

use App\Billing\Party;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * Просьба менеджеру в чате сделки и её закрытие (11.12.2026, владелец по чату Армена: «Поставщик просит реквизиты… Нужно
 * заполнить покупателя» висело, хотя покупателя уже заполнили за менеджера — «путает менеджера, и так во многом»; «должно от нас
 * отправляться сообщение, что прикрепили сами»). Напоминание площадки помечено, что оно просит (`ask` = `need:…`); сделали —
 * просьбы закрыты (`need_done_at`), и если сделал не сам менеджер (сотрудник, выписка), площадка отвечает с цитатой последней
 * просьбы: «Покупателя заполнили сами: …». Менеджер сам — только отметка: о его действии пишет `ManagerSays`. Не просили — тихо.
 * Просьбы шага сделки (`StepAsk`) закрываются своим путём — «За менеджера: …».
 */
final class Needs
{
    public const BUYER = 'need:buyer';

    public const SIGNED = 'need:signed';

    public const PAY = 'need:pay';

    public const ORIGINALS = 'need:originals';

    public const FILE = 'need:file';

    public const SLIP = 'need:slip';

    public const KINDS = [self::BUYER, self::SIGNED, self::PAY, self::ORIGINALS, self::FILE, self::SLIP];

    public static function is(?string $ask): bool
    {
        return $ask !== null && str_starts_with($ask, 'need:');
    }

    /** Напоминание в чат сделки с меткой, что оно просит. */
    public static function ask(Chat $chat, string $kind, string $text, iterable $media = []): Message
    {
        return app(PlatformMessage::class)($chat, $text, ask: $kind, media: $media);
    }

    /** Покупатель сделки готов к счёту и договору (`Deal::buyerGap` пуст) — просьба «Нужно заполнить покупателя» сделана. */
    public static function buyerReady(Deal $deal, ?User $by): void
    {
        $deal = $deal->fresh(['contract.buyer.party', 'offer', 'buyer']);
        if ($deal?->contract?->buyer && $deal->isActive() && $deal->buyerGap() === null) {
            self::done($deal, self::BUYER, $by, 'Покупателя заполнили сами: '.$deal->contract->buyer->name);
        }
    }

    /** То же по контрагенту (скан паспорта приложили): идущие сделки, где он покупатель по договору. */
    public static function buyerReadyFor(Party $party, ?User $by): void
    {
        $users = User::where('party_id', $party->id)->pluck('id');
        if ($users->isEmpty()) {
            return;
        }
        DealContract::whereIn('buyer_user_id', $users)->pluck('deal_id')
            ->each(fn ($id) => ($deal = Deal::find($id)) && self::buyerReady($deal, $by));
    }

    /**
     * Сделано то, о чём просили. `$text` — ответ площадки, если сделал не сам менеджер (null — только отметка). После коммита:
     * иначе ответ ушёл бы, а сохранение откатилось.
     */
    public static function done(Deal $deal, string $kind, ?User $by, ?string $text): void
    {
        $id = $deal->id;
        $byId = $by?->id;
        DB::afterCommit(function () use ($id, $kind, $byId, $text) {
            $deal = Deal::with(['offer', 'buyer'])->find($id);
            if (! $deal?->offer_id || ! $deal->buyer_id) {
                return;
            }
            $chat = Chat::where('offer_id', $deal->offer_id)->where('user_id', $deal->buyer_id)->whereNull('manager_id')->first();
            if (! $chat) {
                return;
            }
            $open = Message::where('chat_id', $chat->id)->where('ask', $kind)->whereNull('need_done_at')->whereNull('deleted_at');
            $last = (clone $open)->max('seq');
            if (! $last) {
                return;
            }
            $open->update(['need_done_at' => now()]);
            if ($text === null || $byId === $deal->buyer_id || ! $deal->offer->chatOpenFor($deal->buyer)) {
                return;
            }
            rescue(fn () => app(PlatformMessage::class)(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), $text, replyTo: (int) $last), report: true);
        });
    }
}
