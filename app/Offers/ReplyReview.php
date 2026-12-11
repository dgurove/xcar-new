<?php

namespace App\Offers;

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
#[Fillable(['deal_id', 'offer_id', 'message_id', 'state', 'done_by', 'done_at'])]
class ReplyReview extends Model
{
    use FastAttributes;

    public const PENDING = 'pending';

    public const DONE = 'done';

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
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
            DB::afterCommit(function () use ($letters) {
                $read = app(ReadSettled::class);
                foreach (array_unique($letters) as $id) {
                    $read->message((int) $id);
                }
            });
        }

        return $done;
    }

    /**
     * Разборы ушедших сделок (отменена, закрыта) — разобраны (11.12.2026; до того — разово `deals:close-stale-reviews` 10.11): они
     * нигде не видны (`waiting` берёт только идущие), но висели ждущими и могли ожить, если сделку восстановят. Зовёт сторож писем
     * (`OnInsurerReply::sweep`). @return int сколько закрыто
     */
    public static function closeStale(): int
    {
        return self::finish(self::pending()->whereDoesntHave('deal', fn ($q) => $q->active()), null);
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
     * (`ReplyKind::lead`), его вид и все письма, новые сверху. Раз на запрос. Писем нет — null.
     *
     * @return array{letter: Message, kind: ReplyKind, letters: Collection<int, Message>}|null
     */
    public static function leadOf(Deal $deal): ?array
    {
        $id = $deal->id;
        $load = function () use ($id) {
            $letters = self::pending()->where('deal_id', $id)->with('message.attachments')->get()->pluck('message')->filter()
                ->sortByDesc(fn (Message $m) => $m->date_at?->getTimestamp() ?? 0)->values();
            $lead = ReplyKind::lead($letters);

            return $lead ? ['letter' => $lead, 'kind' => ReplyKind::of($lead), 'letters' => $letters] : null;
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
     * Что делать с письмами на разборе (30.11.2026, вкладка «Поставщик ответил» группами по делу, `ReplyKind::ACTIONS`): offer_id →
     * когда пришло первое, главное письмо (`ReplyKind::lead`) и его вид. Одним запросом на все идущие сделки, как `waiting`.
     *
     * @return Collection<int, array{since: Carbon, letter: Message, kind: ReplyKind, count: int}>
     */
    public static function leads(): Collection
    {
        $load = fn () => self::pending()->whereHas('deal', fn ($q) => $q->active())->with('message.attachments')->get()
            ->filter(fn (self $r) => $r->message !== null)->groupBy('offer_id')
            ->map(function (Collection $rows) {
                $letters = $rows->pluck('message');
                $lead = ReplyKind::lead($letters);

                return ['since' => $rows->min('created_at'), 'letter' => $lead, 'kind' => ReplyKind::of($lead), 'count' => $letters->count()];
            });

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }
}
