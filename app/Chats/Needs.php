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
 * просьбы: «Покупателя заполнили сами» с реквизитами. Менеджер сам — его сообщением (`ManagerSays`); прочее — только отметка. Не просили — тихо.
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

    /** Новый документ об оплате поставщику после пройденного шага оплаты (18.12.2026, `AskPaymentProof`): под просьбой — «Приложить». */
    public const PROOF = 'need:proof';

    public const KINDS = [self::BUYER, self::SIGNED, self::PAY, self::ORIGINALS, self::FILE, self::SLIP, self::PROOF];

    public static function is(?string $ask): bool
    {
        return $ask !== null && str_starts_with($ask, 'need:');
    }

    /** Напоминание в чат сделки с меткой, что оно просит. */
    public static function ask(Chat $chat, string $kind, string $text, iterable $media = []): Message
    {
        return app(PlatformMessage::class)($chat, $text, ask: $kind, media: $media);
    }

    /**
     * Покупатель сделки готов к счёту и договору (`Deal::buyerGap` пуст) — в чат его реквизиты целиком, а не имя (12.12.2026, владелец
     * по Shacman 2610111703: «„Марина Минакова“ ни о чём не говорит — нам ФИО нужно и паспорт»): строки `buyerCard` и сканы паспорта.
     * Заполнил менеджер сам — его сообщением «Заполнил покупателя» (`ManagerSays`), ответом на открытую просьбу; заполнили за него —
     * ответом площадки «Покупателя заполнили сами» на просьбу. Та же карточка уже в чате — второй раз не пишется; данных не хватает — ничего.
     */
    public static function buyerReady(Deal $deal, ?User $by, bool $picked = false): void
    {
        $deal = $deal->fresh(['contract.buyer.party', 'offer', 'buyer']);
        $party = $deal?->contract?->buyer?->party;
        if (! $party || ! $deal->isActive() || $deal->buyerGap() !== null) {
            return;
        }
        [$lines, $media] = self::buyerCard($party);
        if ($by && $by->id === $deal->buyer_id && \App\Chats\ManagerSays::own($by)) {
            $chat = self::chatOf($deal);
            $text = 'Заполнил покупателя'."\n".$lines;
            if (! $chat || ! Message::where('chat_id', $chat->id)->where('text', 'like', '%'.$lines)->whereNull('deleted_at')->exists()) {
                ManagerSays::post($deal->offer, $by, $text, self::open($deal, self::BUYER), $media);
            }
            self::done($deal, self::BUYER, $by, null);

            return;
        }
        self::done($deal, self::BUYER, $by, 'Покупателя заполнили сами'."\n".$lines, $media);
    }

    /** Реквизиты покупателя строками, как поставщику (`Party::requisitesText`), и сканы паспорта вложением. @return array{string, iterable} */
    public static function buyerCard(Party $party): array
    {
        return [$party->requisitesText(), $party->getMedia('passport')];
    }

    /** Последняя открытая просьба этого вида в чате сделки. */
    public static function open(Deal $deal, string $kind): ?Message
    {
        $chat = self::chatOf($deal);

        return $chat ? Message::where('chat_id', $chat->id)->where('ask', $kind)->whereNull('need_done_at')->whereNull('deleted_at')->latest('seq')->first() : null;
    }

    private static function chatOf(Deal $deal): ?Chat
    {
        return $deal->offer_id && $deal->buyer_id ? Chat::where('offer_id', $deal->offer_id)->where('user_id', $deal->buyer_id)->whereNull('manager_id')->first() : null;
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
    public static function done(Deal $deal, string $kind, ?User $by, ?string $text, iterable $media = []): void
    {
        $id = $deal->id;
        $byId = $by?->id;
        $media = is_array($media) ? $media : iterator_to_array($media, false);
        DB::afterCommit(function () use ($id, $kind, $byId, $text, $media) {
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
            rescue(fn () => app(PlatformMessage::class)(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), $text, media: $media, replyTo: (int) $last), report: true);
        });
    }
}
