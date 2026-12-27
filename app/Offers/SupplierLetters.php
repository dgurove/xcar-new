<?php

namespace App\Offers;

use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SendState;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Workflow\Position;
use App\Workflow\Track;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Письма поставщика и шаг сделки — одна дверь на три вопроса (11.12.2026, владелец по Prado 8392/046/02875/26: «у нас в разных
 * местах одни и те же проверки по несколько раз разными способами вместо единых дверей»). До неё около двадцати мест отвечали
 * каждое по-своему (ящик deal@ или любой, с текстом или с файлом, после нашего письма или нет) и только в момент события:
 * - `isReply` — это ответ поставщика по машине (не автоответ, не наше), `replies` — его ответы после момента, кроме разобранных
 *   «Ответ не нужен»;
 * - `isInvoice` — это его счёт, по которому двигается шаг: текст счёта и файл (громкое «Прислали счёт» — по одним словам, PDF мог не
 *   разобраться). Порядок с нашим письмом не важен (10.12.2026, владелец: «прислали счёт —
 *   значит реквизиты у них есть»), письмо с одним файлом без слов счёта — не счёт (17.11.2026, ЭПТС у 5491/046/00861/26);
 * - `isStepLetter` — наше письмо засчитывается письмом шага, `stepLetter` — последнее такое после входа в шаг.
 * - `contacted` — поставщику вообще писали: без этого «Письмо о покупке» вперёд не пройти (`Workflow\Actions\TakeExit`).
 * Пересчёт шага по этим ответам — `Workflow\Actions\SyncSupplierStep`.
 */
final class SupplierLetters
{
    /**
     * Поставщик о нашем интересе знает (24.12.2026, владелец по Z691/046/10462/26: «Спросить менеджера и запланировать письмо» прошло
     * шаг как «Поставщик согласовал», а Альфе никто не писал четыре дня): ему ушло любое наше письмо по машине (и доп. запрос; сбой и
     * возврат — нет), сотрудник отметил «сообщили сами» (`SkipLetter`) или он сам ответил после начала сделки — объявление о лоте,
     * которым машина к нам пришла, не ответ.
     */
    public static function contacted(Offer $offer): bool
    {
        // Шаг своё письмо уже знает (`Position::letterStatus`): засчитано, сообщили сами, переписка была до сделки.
        $payload = $offer->position(Track::Sale)?->payload ?? [];
        $bounced = isset($payload['letter_bounced']) ? (int) ($payload['letter_id'] ?? 0) : 0;
        if ((! $bounced && (isset($payload['letter_at']) || isset($payload['letter_skip'])))
            || OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::Note->value)->whereNotNull('payload->by_hand_template')->exists()) {
            return true;
        }
        if (InterestLetter::ours()->whereKeyNot($bounced)->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id))->with('addresses')->oldest('id')->get()
            ->contains(fn (Message $m) => InterestLetter::toSupplier($m, $offer))) {
            return true;
        }
        $since = Deal::where('offer_id', $offer->id)->min('created_at') ?? $offer->position(Track::Sale)?->entered_at;

        return $since && self::replies($offer, Carbon::parse($since), handled: false)->contains(fn (Message $m) => ! InsurerReplies::announces($m));
    }

    /** Ответ поставщика: входящее ящика продаж, от поставщика (или пересылка сотрудника), не автоответ, есть слова или файлы. */
    public static function isReply(Message $message): bool
    {
        $message->loadMissing('account');

        return $message->direction === Direction::In && $message->account?->scope === Scope::Offers
            && $message->isFromVendor() && ! $message->isAutomatic()
            && ($message->replyText() !== '' || InsurerReplies::hasFiles($message));
    }

    /**
     * Ответы поставщика по машине позже `$since` (все ветки; `$thread` — только эта), новое первым. Разобранный «Ответ не нужен»
     * (`Position::replyHandled`, запись `reply_handled` в «Истории») не воскресает: раньше отметки — не в счёт. `$handled = false` —
     * без этой отсечки: счёт — факт, а не реплика разговора, «Ответ не нужен» его не отменяет (`SyncSupplierStep`).
     *
     * @return Collection<int, Message>
     */
    public static function replies(Offer $offer, CarbonInterface $since, ?int $thread = null, bool $handled = true): Collection
    {
        $handled = ! $handled ? null : OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::Note->value)->where('payload->reply_handled', true)->max('created_at');
        $from = $handled && Carbon::parse($handled)->gt($since) ? Carbon::parse($handled) : $since;

        return Message::where('direction', Direction::In)->where('date_at', '>', $from)
            ->whereHas('thread', fn ($q) => $q->where('offer_id', $offer->id)->when($thread, fn ($t) => $t->whereKey($thread)))
            ->with(['account', 'attachments'])->orderByDesc('date_at')->orderByDesc('id')->get()
            ->filter(fn (Message $m) => self::isReply($m))->values();
    }

    /**
     * Ответ на письмо шага, который ждёт прочтения (`Position::letterStatus` — `replied`): самый новый; разобран прежде, а отметка у шага
     * осталась — всё равно он (закрыли до 27.12.2026, когда шаг не отпускался). Одна дверь: задача, лента «Прочитать письма», `settleStep`.
     */
    public static function stepReply(Offer $offer): ?Message
    {
        $position = $offer->position(Track::Sale);
        if ($position?->letterStatus() !== 'replied') {
            return null;
        }
        $since = $position->letterAt() ?? $position->entered_at;

        return self::replies($offer, $since)->first() ?? self::replies($offer, $since, handled: false)->first();
    }

    /**
     * Ответ на наше письмо шага, а не на доп. запрос (ПТС, осмотр — `ExtraRequest::only`): в ветке письма шага — да; в ветке, где мы
     * писали только доп. запрос, — нет (`MarkSupplierLetter::replyAfter` так считал с 25.11.2026, приход письма — нет; одна дверь).
     */
    public static function answersStep(Position $position, Message $reply): bool
    {
        $stepThread = isset($position->payload['letter_id']) ? Message::whereKey($position->payload['letter_id'])->value('thread_id') : null;
        if (! $stepThread || (int) $reply->thread_id === (int) $stepThread) {
            return true;
        }

        return ! Message::where('thread_id', $reply->thread_id)->where('direction', Direction::Out)->whereNotNull('requests')->get(['requests'])
            ->contains(fn (Message $m) => ExtraRequest::only($m->requests));
    }

    /** Счёт поставщика: письмо со словами счёта (`ReplyKind::Invoice`) и файлом (`InsurerReplies::hasFiles`). */
    public static function isInvoice(Message $message): bool
    {
        return ReplyKind::of($message) === ReplyKind::Invoice && InsurerReplies::hasFiles($message);
    }

    /**
     * Наше письмо — письмо этого шага: не сбой с ящика продаж в ветке машины, не только доп. запрос (`ExtraRequest::only`),
     * на шаге реквизитов — с реквизитами (`MarkSupplierLetter::carriesRequisites`). `$strict = false` — без проверки реквизитов:
     * сотрудник сам сказал, что письмо было («Реквизиты уже отправлены», `SkipLetter`).
     */
    public static function isStepLetter(Position $position, Message $message, bool $strict = true): bool
    {
        $message->loadMissing(['account', 'thread']);
        if ($message->direction !== Direction::Out || $message->account?->scope !== Scope::Offers || (int) $message->thread?->offer_id !== (int) $position->offer_id
            || $message->send_state === SendState::Failed
            || ExtraRequest::only($message->requests)) {
            return false;
        }

        return ! $strict || ! $position->stage->isRequisitesStep() || MarkSupplierLetter::carriesRequisites($message, $position->offer?->deal);
    }

    /**
     * Последнее наше ушедшее письмо этого шага после входа в него (`isStepLetter`; ещё в очереди — нет, засчитает отправка). Покупатель
     * сменился (`BuyerChangedForSupplier`, `letters_from`): после прежнего счёта на «Новых реквизитах» (Андрей мог написать
     * «перевыставить» руками до смены), после смены на «Письме с реквизитами» (прежнее письмо — про прежнего).
     */
    public static function stepLetter(Position $position, bool $strict = true): ?Message
    {
        $from = isset($position->payload['letters_from']) ? Carbon::parse($position->payload['letters_from']) : $position->entered_at;

        return Message::where('direction', Direction::Out)->where('date_at', '>', $from)
            ->where(fn ($q) => $q->where('send_state', SendState::Sent)->orWhereNull('send_state'))
            ->whereHas('thread', fn ($q) => $q->where('offer_id', $position->offer_id))
            ->with(['account', 'thread'])->orderByDesc('date_at')->orderByDesc('id')->get()
            ->first(fn (Message $m) => self::isStepLetter($position, $m, $strict));
    }
}
