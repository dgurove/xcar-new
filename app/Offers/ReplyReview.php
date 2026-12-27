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
#[Fillable(['deal_id', 'offer_id', 'message_id', 'state', 'done_by', 'done_at', 'topic', 'topic_by'])]
class ReplyReview extends Model
{
    use FastAttributes;

    public const PENDING = 'pending';

    public const DONE = 'done';

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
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
     * @return array{letter: Message, topic: LetterTopic, letters: Collection<int, Message>, also: list<LetterTopic>}|null
     */
    private static function sorted(Collection $reviews): ?array
    {
        $rows = $reviews->filter(fn (self $r) => $r->message !== null)
            ->sortByDesc(fn (self $r) => $r->message->date_at?->getTimestamp() ?? 0)->unique(fn (self $r) => \App\Mail\Twins::key($r->message))
            ->map(fn (self $r) => ['letter' => $r->message, 'topic' => $r->topic()])->values();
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

    /**
     * Закрыть разбор писем — одна дверь (показали менеджеру, «Ничего не показывать», шаг, ответ поставщику, просьба реквизитов
     * по письму): письма разобраны — значит прочитаны (`ReadSettled::message`, 23.11.2026). @return int сколько закрыто
     */
    public static function finish(Builder|Collection $reviews, ?User $by): int
    {
        $query = $reviews instanceof Builder ? $reviews->pending() : self::pending()->whereIn('id', $reviews->pluck('id'));
        $letters = (clone $query)->pluck('message_id')->all();
        $done = $query->update(['state' => self::DONE, 'done_by' => $by?->id, 'done_at' => now()]);
        if ($letters) {
            DB::afterCommit(function () use ($letters, $by) {
                $read = app(ReadSettled::class);
                foreach (array_unique($letters) as $id) {
                    $read->message((int) $id);
                }
                // То же письмо отмечено и у вывоза (`Logistics\PickupMail`) — разобрали один раз (22.12.2026: «Прочитано» жали дважды).
                Transport::query()->supplierWrote()->whereIn('supplier_wrote_message_id', $letters)->get()
                    ->each(fn (Transport $t) => app(NoteSupplierLetter::class)->settle($t, $by));
            });
        }

        return $done;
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
            ->selectRaw('offer_id, min(created_at) as at')->groupBy('offer_id')
            ->pluck('at', 'offer_id')->map(fn ($at) => Carbon::parse($at));

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }

    /**
     * Письма разбора одной сделки для шторки отказа (`x-deal.declined-sheet`): главное
     * (`LetterTopic::lead`), его тема, все письма, новые сверху, и что ещё просят. Раз на запрос. Писем нет — null.
     *
     * @return array{letter: Message, topic: LetterTopic, letters: Collection<int, Message>, also: list<LetterTopic>}|null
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

                return ['since' => $rows->min('created_at'), 'letter' => $lead['letter'], 'topic' => $lead['topic'], 'also' => $lead['also'], 'count' => $lead['letters']->count()];
            });

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }
}
