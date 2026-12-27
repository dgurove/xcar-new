<?php

namespace App\Offers;

use App\Logistics\Actions\NoteSupplierLetter;
use App\Logistics\Transport;
use App\Mail\Actions\ReadSettled;
use App\Mail\Message;
use App\Support\FastAttributes;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Письмо страховой по идущей сделке ждёт админа (03.11.2026, владелец: «сделка падает в CRM в „Разобрать ответ“»): менеджер о
 * нём не знает ничего, пока админ не покажет выбранное (`Actions\Disclose`) или не решит «Ничего не показывать». Ставит
 * `Listeners\OnInsurerReply::queue`, письмо — одно на строку.
 */
#[Fillable(['deal_id', 'offer_id', 'message_id', 'state', 'done_by', 'done_at', 'topic', 'topic_by', 'asked_at', 'back_at'])]
class ReplyReview extends Model
{
    use FastAttributes;

    public const PENDING = 'pending';

    /** Вопрос поставщика у менеджера (27.12.2026): задачи у сотрудника нет, письмо не закрыто (`ask`, `back`). */
    public const ASKED = 'asked';

    public const DONE = 'done';

    /** Менеджер молчит дольше (рабочие часы, `Tasks\Due`) — письмо возвращается сотруднику. */
    private const SILENCE = 'h4';

    protected function casts(): array
    {
        return ['done_at' => 'datetime', 'asked_at' => 'datetime', 'back_at' => 'datetime'];
    }

    /** Чего хочет поставщик (`LetterTopic`): поправил сотрудник («Это про другое…») — его слово, иначе по словам письма. */
    public function topic(): LetterTopic
    {
        return ($this->topic ? LetterTopic::tryFrom($this->topic) : null) ?? LetterTopic::of($this->message, $this->offer);
    }

    /**
     * Письма разбора одной машины: главное и что ещё просят. Одно и то же письмо из двух ящиков — один раз (`Mail\Twins`).
     *
     * @param  Collection<int, self>  $reviews
     * @return array{letter: Message, topic: LetterTopic, review: self, letters: Collection<int, Message>, also: list<LetterTopic>}|null
     */
    private static function sorted(Collection $reviews): ?array
    {
        $rows = $reviews->filter(fn (self $r) => $r->message !== null)
            ->sortByDesc(fn (self $r) => $r->message->date_at?->getTimestamp() ?? 0)->unique(fn (self $r) => \App\Mail\Twins::key($r->message))
            ->map(fn (self $r) => ['letter' => $r->message, 'topic' => $r->topic(), 'review' => $r])->values();
        $lead = LetterTopic::lead($rows);
        if (! $lead) {
            return null;
        }
        $also = $rows->reject(fn (array $r) => $r['letter']->is($lead['letter']))->pluck('topic')
            ->filter(fn (LetterTopic $t) => $t->asks() && $t !== $lead['topic'])->unique()->values()->all();

        return $lead + ['letters' => $rows->pluck('letter'), 'also' => $also];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('reply_reviews.state', self::PENDING);
    }

    /** Поставщик ещё без ответа: ждёт нас или менеджера. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('reply_reviews.state', [self::PENDING, self::ASKED]);
    }

    /**
     * Вопрос показали менеджеру (27.12.2026: из 56 писем с вопросом, закрытых показом, на 28 поставщик ждал ответа больше трёх дней или не
     * дождался; Knewstar 4292/046/04802/26): письмо ждёт менеджера, а не закрыто. Закрывает его ответ поставщику или «Ответ не нужен».
     *
     * @param  Collection<int, self>  $reviews
     */
    public static function ask(Collection $reviews, User $by): void
    {
        if ($reviews->isEmpty()) {
            return;
        }
        self::pending()->whereIn('id', $reviews->pluck('id'))->update(['state' => self::ASKED, 'asked_at' => now(), 'back_at' => null]);
        self::readSoon($reviews->pluck('message_id')->all(), $by);
    }

    /** Вопрос пришёл ответом на письмо шага — ход по шагу не наш, пока менеджер не ответит: вернётся разбором (`back`). */
    public static function hold(Deal $deal): void
    {
        $deal->offer->unsetRelation('positions')->position(\App\Workflow\Track::Sale)?->setRelation('offer', $deal->offer)
            ->replyHandled(note: 'Вопрос поставщика показали менеджеру');
    }

    /**
     * Писем на разборе не осталось — ответ на письмо шага разобран, снова ждём поставщика (`Position::replyHandled`). Последний ответ без
     * разбора («Спасибо», объявление) ещё не читали — шаг держим: закрыли прежнее письмо, а не его (27.12.2026). `$seen` — письмо, что
     * прочитали сейчас, а разбора у него нет.
     */
    public static function settleStep(Deal $deal, ?Message $seen = null): bool
    {
        $offer = $deal->offer->unsetRelation('positions');
        $position = $offer->position(\App\Workflow\Track::Sale)?->setRelation('offer', $offer);
        if ($position?->letterStatus() !== 'replied' || self::pending()->where('deal_id', $deal->id)->exists()) {
            return false;
        }
        $last = SupplierLetters::stepReply($offer);

        return (! $last || $last->is($seen) || self::read($deal, $last)) && $position->replyHandled();
    }

    /** Письмо или его двойник из другого ящика (сутки, `Mail\Twins`) уже разобрали. */
    private static function read(Deal $deal, Message $letter): bool
    {
        $key = \App\Mail\Twins::key($letter);

        return self::where('deal_id', $deal->id)->where('state', '!=', self::PENDING)->with('message.attachments')->get()
            ->contains(fn (self $r) => $r->message_id === $letter->id || ($r->message && \App\Mail\Twins::key($r->message) === $key
                && $r->message->date_at?->diffInHours($letter->date_at, true) <= 24));
    }

    /** Менеджер ответил в чате сделки — вопросы поставщика снова у сотрудника, со словами менеджера (`managerSaid`). */
    public static function back(Deal $deal): int
    {
        return self::where('deal_id', $deal->id)->where('state', self::ASKED)->update(['state' => self::PENDING, 'back_at' => now()]);
    }

    /** Молчит дольше четырёх рабочих часов — вернуть сотруднику (`offers:tick`). @return int сколько писем */
    public static function sweep(): int
    {
        $rows = self::where('state', self::ASKED)->whereHas('deal', fn ($q) => $q->active())->with('deal.offer')->get()
            ->filter(fn (self $r) => \App\Tasks\Due::of(self::SILENCE, $r->asked_at)?->isPast());
        foreach ($rows->groupBy('deal_id') as $list) {
            self::whereIn('id', $list->pluck('id'))->where('state', self::ASKED)->update(['state' => self::PENDING, 'back_at' => now()]);
            Actions\Disclose::publish($list->first()->deal);
            \App\Offers\OfferTabs::forget();
        }

        return $rows->count();
    }

    /**
     * Вопросы поставщика, что сейчас у менеджера, — строкой в ходе сделки. @return Collection<int, self> новые сверху
     */
    public static function askedOf(Deal $deal): Collection
    {
        return self::where('deal_id', $deal->id)->where('state', self::ASKED)->with(['message.attachments', 'offer.vendor'])->get()
            ->filter(fn (self $r) => $r->message !== null)->sortByDesc(fn (self $r) => $r->message->date_at?->getTimestamp() ?? 0)
            ->unique(fn (self $r) => \App\Mail\Twins::key($r->message))->values();
    }

    /**
     * Что менеджер написал после показа — рядом с письмом, чтобы ответить поставщику его словами. Последние три сообщения; «Напомните
     * в …» — не ответ. @return Collection<int, \App\Chats\Message>
     */
    public function managerSaid(): Collection
    {
        $buyer = $this->deal?->buyer_id;
        if (! $this->asked_at || ! $buyer) {
            return collect();
        }

        return \App\Chats\Message::whereHas('chat', fn ($q) => $q->where('offer_id', $this->offer_id)->where('user_id', $buyer))
            ->where('author_id', $buyer)->where('created_at', '>=', $this->asked_at)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('text')->orWhere('text', 'not like', 'Напомните %'))
            ->with('files')->latest('id')->limit(3)->get()->reverse()->values();
    }

    /**
     * Закрыть разбор писем — одна дверь (показали менеджеру, «Ничего не показывать», шаг, ответ поставщику, просьба реквизитов
     * по письму): письма разобраны — значит прочитаны (`ReadSettled::message`, 23.11.2026). @return int сколько закрыто
     */
    public static function finish(Builder|Collection $reviews, ?User $by): int
    {
        $query = $reviews instanceof Builder ? $reviews->open() : self::open()->whereIn('id', $reviews->pluck('id'));
        $letters = (clone $query)->pluck('message_id')->all();
        $done = $query->update(['state' => self::DONE, 'done_by' => $by?->id, 'done_at' => now()]);
        self::readSoon($letters, $by);

        return $done;
    }

    /** Письма разобраны или у менеджера — прочитаны; то же письмо у вывоза — тоже. @param list<int> $letters */
    private static function readSoon(array $letters, ?User $by): void
    {
        $letters && DB::afterCommit(function () use ($letters, $by) {
            $read = app(ReadSettled::class);
            foreach (array_unique($letters) as $id) {
                $read->message((int) $id);
            }
            // То же письмо отмечено и у вывоза (`Logistics\PickupMail`) — разобрали один раз (22.12.2026: «Прочитано» жали дважды).
            Transport::query()->supplierWrote()->whereIn('supplier_wrote_message_id', $letters)->get()
                ->each(fn (Transport $t) => app(NoteSupplierLetter::class)->settle($t, $by));
        });
    }

    /**
     * Письмо само прошло шаг (оплата получена, просьба реквизитов — `OnInsurerReply::paid|requisitesAsked`): разбирать нечего —
     * разбор закрыт, а не заведён. До 30.11.2026 закрывали только уже заведённый, а заводил его `queue` после шага — и четыре
     * «Денежные средства на счету» Альфы висели в «Поставщик ответил» на «Подготовке договора».
     */
    public static function settle(Deal $deal, Message $message): void
    {
        $review = self::firstOrCreate(['message_id' => $message->id], ['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => self::PENDING]);
        self::finish(self::whereKey($review->id), null);
    }

    /**
     * Ждущие разбора по предложениям: offer_id → когда пришло первое (списки «Сделок» спрашивают одним запросом, как
     * `RepriceAsk::dealDue`). @return Collection<int, Carbon>
     */
    public static function waiting(): Collection
    {
        // Только идущие сделки: разбор отменённой или закрытой не держит машину в «Ваш ход» и не липнет к следующей сделке.
        $load = fn () => self::pending()->whereHas('deal', fn ($q) => $q->active())
            ->selectRaw('offer_id, min(coalesce(back_at, created_at)) as at')->groupBy('offer_id')
            ->pluck('at', 'offer_id')->map(fn ($at) => Carbon::parse($at));

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }

    /**
     * Письма разбора одной сделки для шторки отказа (`x-deal.declined-sheet`): главное
     * (`LetterTopic::lead`), его тема, все письма, новые сверху, и что ещё просят. Раз на запрос. Писем нет — null.
     *
     * @return array{letter: Message, topic: LetterTopic, review: self, letters: Collection<int, Message>, also: list<LetterTopic>}|null
     */
    public static function leadOf(Deal $deal): ?array
    {
        $id = $deal->id;
        $load = function () use ($id) {
            return self::sorted(self::pending()->where('deal_id', $id)->with(['message.attachments', 'offer.vendor'])->get());
        };

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }

    /**
     * Письмо строкой вкладки «Поставщик ответил» (30.11.2026): что написал поставщик (`InsurerReplies::words`); счёт — «Прислали
     * счёт» (слова у Альфы — шаблон «Внимание!!! Оплата принимается только от плательщика…», файл — «5.pdf»); слов нет — о чём письмо.
     */
    public static function line(Message $letter): string
    {
        $kind = ReplyKind::of($letter);

        return $kind === ReplyKind::Invoice ? $kind->title() : (InsurerReplies::words($letter) ?: $kind->title());
    }

    /**
     * Что делать с письмами на разборе (30.11.2026, вкладка «Поставщик ответил» группами по делу; с 27.12.2026 — по теме, `LetterTopic`):
     * offer_id → когда пришло первое, главное письмо, его тема и что ещё просят. Одним запросом на все идущие сделки, как `waiting`.
     *
     * @return Collection<int, array{since: Carbon, letter: Message, topic: LetterTopic, also: list<LetterTopic>, count: int}>
     */
    public static function leads(): Collection
    {
        $load = fn () => self::pending()->whereHas('deal', fn ($q) => $q->active())->with(['message.attachments', 'offer.vendor'])->get()
            ->filter(fn (self $r) => $r->message !== null)->groupBy('offer_id')
            ->map(function (Collection $rows) {
                $lead = self::sorted($rows);

                return ['since' => $rows->map(fn (self $r) => $r->back_at ?? $r->created_at)->min(), 'letter' => $lead['letter'], 'topic' => $lead['topic'], 'also' => $lead['also'], 'count' => $lead['letters']->count()];
            });

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }
}
