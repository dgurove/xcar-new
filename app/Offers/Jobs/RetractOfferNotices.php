<?php

namespace App\Offers\Jobs;

use App\Live\Publisher;
use App\Live\Topics;
use App\Notifications\DealOpenedNotice;
use App\Notifications\GalleryInterestOnSaleNotice;
use App\Notifications\Notice;
use App\Notifications\OfferPublishedNotice;
use App\Notifications\OffersShownNotice;
use App\Notifications\UrgentOfferNotice;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Telegram\Bot;
use App\Telegram\ChatMessage;
use App\Telegram\Offers\Cards;
use App\Telegram\Offers\OffersBot;
use App\Users\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Предложение больше не открыто человеку (ушло в сделку, снято, срок вышел, выпал из волны): его анонс убирается —
 * карточка бота предложений в Telegram и «Новое предложение» в ленте. Владелец 10.10.2026: Ситрак опубликовали, через
 * две минуты он ушёл в сделку, а у менеджеров карточка с фото и ценой так и висела — «они перешли, и он доступен».
 * Кому оно по-прежнему открыто (свой резерв, публикация сделки для других), у того уведомления остаются; карточка бота — PDF для
 * клиента — уходит у всех, как только машина не в продаже. С 13.10.2026 — все уведомления
 * о предложении (`TYPES`) и их сообщения основного бота (`Notice::offerSubject`); зовут и при сдвиге волны на будущее.
 */
final class RetractOfferNotices implements ShouldQueue
{
    use Queueable;

    /** Уведомления «о предложении целиком»: их смысл — «вот машина, смотрите». */
    // `NewOffersNotice` об одной машине тоже несёт `offer` (24.11.2026: Krone 2611244522 закрыли до эксклюзива Ромы — строка
    // «Новое предложение» у менеджера осталась).
    private const TYPES = [OfferPublishedNotice::class, UrgentOfferNotice::class,
        GalleryInterestOnSaleNotice::class, DealOpenedNotice::class, OffersShownNotice::class, \App\Notifications\NewOffersNotice::class];

    public function __construct(public int $offerId)
    {
        $this->afterCommit();
    }

    /** Человеку сузили круг (группа, режим «Выбранные», передача покупателя): проверить каждую машину его уведомлений. */
    public static function forUser(User $user): void
    {
        DatabaseNotification::whereIn('type', self::TYPES)->where('notifiable_type', User::class)->where('notifiable_id', $user->id)
            ->whereNotNull('data->offer')->pluck('data')
            ->map(fn ($d) => (is_array($d) ? $d : json_decode($d, true))['offer'] ?? null)->filter()->unique()
            ->each(fn ($number) => ($id = Offer::where('number', $number)->value('id')) ? self::dispatch($id) : null);
    }

    /**
     * Пост в группе WhatsApp (24.11.2026: Krone и Howo ушли туда «Всем сразу», потом стали эксклюзивом Ромы — пост висел у всех):
     * машина в продаже, но уже не всем (`Queue::narrowed`) — пост удаляется у всех, строка очереди тоже, и откроется всем снова —
     * уйдёт заново (`Queue::group`). Ушедшую из продажи не трогаем. Сбой связи — строка остаётся, попробует следующий отзыв.
     */
    private function group(Offer $offer): void
    {
        $key = 'offer:'.$offer->id;
        $sent = DB::table('whatsapp_messages')->where('key', $key)->where('kind', 'group')->whereNotNull('message_id')->exists();
        $gateway = app(\App\WhatsApp\Gateway::class);
        // Ждёт новую цену продажи (`AskNewPrice`) — пост с прежней ценой убираем, хотя приём закрыт.
        $repricing = $offer->state === OfferState::Open && $offer->new_price_at;
        if (! $sent || ! $gateway->configured() || ! ($repricing || \App\WhatsApp\Queue::narrowed($offer))) {
            return;
        }
        try {
            $gateway->revoke($key);
            DB::table('whatsapp_messages')->where('key', $key)->where('kind', 'group')->delete();
        } catch (Throwable $e) {
            Log::info('WhatsApp: пост машины в группе не удалился', ['offer' => $offer->id, 'error' => $e->getMessage()]);
        }
    }

    public function handle(OffersBot $bot, Bot $main, Publisher $publish): void
    {
        $offer = Offer::find($this->offerId);
        if (! $offer) {
            return;
        }
        $this->group($offer);
        $cards = DB::table('offer_bot_sent')->where('offer_id', $offer->id)->whereNotNull('message_id')->get();
        $unsent = Cards::unsent($offer);
        $notices = DatabaseNotification::whereIn('type', self::TYPES)->where('data->offer', $offer->number)->get(['id', 'notifiable_id']);
        $sent = ChatMessage::where('subject', Notice::offerSubject($offer->id))->where('direction', ChatMessage::OUT)->whereNull('deleted_at')->get();
        $chats = $sent->isEmpty() ? collect() : User::whereIn('telegram_chat_id', $sent->pluck('chat_id')->unique())->pluck('id', 'telegram_chat_id');
        $ids = $cards->pluck('user_id')->merge($unsent)->merge($notices->pluck('notifiable_id'))->merge($chats->values())->unique();
        if ($ids->isEmpty() && $sent->isEmpty()) {
            return;
        }
        $gone = User::whereIn('id', $ids)->get()->reject(fn (User $u) => $offer->isVisibleTo($u))->keyBy('id');
        // Карточка бота предложений — PDF для клиента: ушла машина из продажи — убираем у всех, и у того, кому она ещё
        // видна (админ, свой резерв), чтобы проданное не переслали. Убрали (удалили или старше 48 ч — переписали подпись) —
        // строка уходит: вернётся машина в продажу, бот пришлёт её снова. Не вышло — строка остаётся, следующая смена
        // состояния попробует ещё.
        $onSale = $offer->state === OfferState::Open && ! $offer->new_price_at;
        foreach ($cards as $card) {
            if (($onSale && ! $gone->has($card->user_id)) || ! $bot->retract((int) $card->chat_id, (int) $card->message_id)) {
                continue;
            }
            DB::table('offer_bot_sent')->where('user_id', $card->user_id)->where('offer_id', $offer->id)->delete();
        }
        // Пара без сообщения (брошенная или «пропущено» из старой ленты) держала бы машину: вернётся — бот её не пришлёт.
        Cards::forgetUnsent($offer, $onSale ? $unsent->intersect($gone->keys())->all() : $unsent->all());
        // Основной бот: «Новое предложение», «Срочно» и прочие о машине — у тех, кому она больше не видна.
        foreach ($sent as $message) {
            // Чат больше ничей (перепривязали Telegram) — сообщение о машине там некому видеть законно.
            $owner = $chats->get($message->chat_id);
            if ($owner && ! $gone->has($owner)) {
                continue;
            }
            try {
                $main->delete((int) $message->chat_id, (int) $message->message_id);
            } catch (Throwable $e) {
                Log::info('Telegram: уведомление о предложении не удалилось', ['message' => $message->id, 'error' => $e->getMessage()]);
            }
            $message->update(['deleted_at' => now()]);
        }
        $stale = $notices->whereIn('notifiable_id', $gone->keys());
        if ($stale->isNotEmpty()) {
            DatabaseNotification::whereIn('id', $stale->pluck('id'))->delete();
            foreach ($stale->pluck('notifiable_id')->unique() as $userId) {
                $publish->badges(Topics::user($gone[$userId]));
            }
        }
    }
}
