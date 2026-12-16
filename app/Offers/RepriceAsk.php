<?php

namespace App\Offers;

use App\Support\FastAttributes;
use App\Support\Money;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Вопрос менеджеру о новой закупочной (28.10.2026, владелец: «ставим менеджера перед фактом — нужно уведомление с вопросом,
 * согласен он или отказывается»; 03.11.2026: «автоматику убрать», спрашивает только админ, в любую сторону, цифрами — ни слова
 * письма). Заводит `Actions\ApplyReprice` на «Спросить», отвечает `Actions\AnswerReprice` — менеджер (страница, Telegram) или админ
 * за него. До ответа у него прежняя закупочная; не ответил к `due_at` (17:00 следующего дня) — горит у нас.
 * Закупочной на xcar нет ни у кого: `shown_*` — то, что он видит (`shownFor`, `shownAs`).
 *
 * Ответ — его новая цена подтверждения (10.11.2026, владелец по 0790/046/09068/26: «Согласен» поменял только закупочную, сумма
 * сделки 5 440 000 осталась при закупочной 5 550 000 — «где ввод его новой цены подтверждения»): видит было → стало
 * (`shown_*` и цена продажи `asking_*`) и вводит цену. По подтверждению она сразу его цена (дальше решаем, как по любому
 * подтверждению); по сделке — `offered`, решает админ: принять, контрпредложение (`countered`, ход снова его) или отказ.
 */
#[Fillable(['reprice_id', 'offer_id', 'bid_id', 'deal_id', 'user_id', 'from_price', 'to_price', 'shown_from', 'shown_to', 'state', 'due_at', 'answered_at', 'answered_by',
    'asking_from', 'asking_to', 'offered_price', 'offered_at', 'counter_price', 'counter_at'])]
class RepriceAsk extends Model
{
    use FastAttributes;

    public const PENDING = 'pending';

    /** Менеджер назвал новую цену по сделке — решаем мы. */
    public const OFFERED = 'offered';

    /** Наше контрпредложение по сделке — ход снова его. */
    public const COUNTERED = 'countered';

    /** Вопрос живой: ждём менеджера или решаем мы. */
    public const OPEN = [self::PENDING, self::OFFERED, self::COUNTERED];

    /** Ход менеджера: ответить на вопрос или на наше контрпредложение. */
    public const HIS_TURN = [self::PENDING, self::COUNTERED];

    public const AGREED = 'agreed';

    public const DECLINED = 'declined';

    /** Погас без ответа: новая переоценка, сделку или подтверждение сняли другим путём. */
    public const VOID = 'void';

    protected function casts(): array
    {
        return ['from_price' => 'int', 'to_price' => 'int', 'shown_from' => 'int', 'shown_to' => 'int', 'due_at' => 'datetime', 'answered_at' => 'datetime',
            'asking_from' => 'int', 'asking_to' => 'int', 'offered_price' => 'int', 'offered_at' => 'datetime', 'counter_price' => 'int', 'counter_at' => 'datetime'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(Bid::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('reprice_asks.state', self::PENDING);
    }

    /** Живые: ждём менеджера или решаем мы. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('reprice_asks.state', self::OPEN);
    }

    public function isPending(): bool
    {
        return $this->state === self::PENDING;
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::OPEN, true);
    }

    /** Менеджер назвал цену — решаем мы. */
    public function isOffered(): bool
    {
        return $this->state === self::OFFERED;
    }

    public function isCountered(): bool
    {
        return $this->state === self::COUNTERED;
    }

    /** Ход менеджера: вопрос или наше контрпредложение. */
    public function hisTurn(): bool
    {
        return in_array($this->state, self::HIS_TURN, true);
    }

    /** Вопрос ещё про живое: подтверждение не сняли, сделку не отменили другим путём. */
    public function alive(): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        return $this->bid_id ? $this->bid?->state === BidState::Active : $this->deal?->state === DealState::Active;
    }

    /**
     * Ждущие вопросы идущих сделок: offer_id → срок ответа. Списки («Сделки» CRM и менеджера, «Ваш ход», бейдж) спрашивают
     * про каждую строку — одним запросом на веб-запрос (в очереди и консоли `once` жил бы весь процесс — там без памяти).
     *
     * @return Collection<int, Carbon>
     */
    public static function dealDue(): Collection
    {
        $load = fn () => self::whereIn('reprice_asks.state', self::HIS_TURN)->whereNotNull('deal_id')->whereHas('deal', fn ($q) => $q->active())
            ->pluck('due_at', 'offer_id')->map(fn ($at) => Carbon::parse($at));

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }

    /** Менеджер назвал цену по идущей сделке — решаем мы: offer_id → когда назвал. Одним запросом, как `dealDue`. */
    public static function dealOffered(): Collection
    {
        $load = fn () => self::where('reprice_asks.state', self::OFFERED)->whereNotNull('deal_id')->whereHas('deal', fn ($q) => $q->active())
            ->pluck('offered_at', 'offer_id')->map(fn ($at) => Carbon::parse($at));

        return \App\Support\Memo::fresh() ? $load() : once($load);
    }

    public function late(): bool
    {
        return $this->hisTurn() && $this->due_at?->isPast();
    }

    /** Его цена подтверждения до вопроса: у сделки — сумма сделки, у подтверждения — его сумма. */
    public function amountWas(): ?int
    {
        // Сумма сделки без вознаграждения сверху (`Deal::salePrice`): её менеджер и подтверждал, её он и назовёт заново.
        $v = $this->deal_id ? $this->deal?->salePrice() : $this->bid?->amount;

        return $v === null ? null : (int) $v;
    }

    /** Цена, на которой сойдёмся при «Принять» / «Согласен»: наше контрпредложение или его. */
    public function settlePrice(): ?int
    {
        return $this->isCountered() ? $this->counter_price : $this->offered_price;
    }

    /**
     * Было → стало для менеджера двумя парами (владелец: «было 5 189 000 → 5 490 000, стало 5 550 000 → 5 700 000»):
     * то, что он видит (`shown_*`), и цена продажи. Цены продажи нет (старый вопрос) — одно число.
     *
     * @return array{was: string, now: string}
     */
    public function pairs(): array
    {
        $pair = fn (?int $a, ?int $b) => Money::nums((int) $a).($b ? ' → '.Money::rub($b) : ' ₽');

        return ['was' => $pair($this->shown_from, $this->asking_from), 'now' => $pair($this->shown_to, $this->asking_to)];
    }

    /**
     * Только «да / нет» на новую закупочную — у гаражной сделки (17.11.2026, владелец по Audi RS 6 Сергея: «она же в гараже, он не
     * вводил цену подтверждения — просто спрашиваем, согласен ли он на новую цену закупки»). Остальным — их новая цена (10.11.2026).
     */
    public function agreesOnly(): bool
    {
        return $this->deal_id !== null && (bool) $this->deal?->isGarage();
    }

    /** Ответил админ за менеджера. */
    public function byStaff(): bool
    {
        return $this->answered_by !== null && $this->answered_by !== $this->user_id;
    }

    /** Срок ответа: 17:00 следующего дня по Москве, как у «Согласия менеджера» (`DeadlineSource::NextDay17`). */
    public static function dueFrom(Carbon $now): Carbon
    {
        // Без ->utc(): база хранит время без пояса в поясе приложения — UTC сохранялся бы как «14:00» вместо 17:00.
        return $now->copy()->setTimezone('Europe/Moscow')->addDay()->setTime(17, 0)->setTimezone(config('app.timezone'));
    }

    /**
     * Что менеджер видит из этой переоценки (закупочной на xcar нет ни у кого — CLAUDE.md): у подтверждения — цена «от»
     * (заявленная вписана рукой или «от» не сдвинулась — для него ничего не поменялось), у сделки — закупочная, у единого счёта
     * ПРАЙМ — заявленная (16.12.2026). Супер-покупателю и покупателю с гаражом — null, цена встаёт молча.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function shownFor(?User $user, Bid|Deal $on, Offer $offer, int $from, int $to): ?array
    {
        if (! $user || $user->isSuperBuyer() || $user->holdsAsBuyer()) {
            return null;
        }
        if ($on instanceof Bid) {
            if ($offer->publish_price !== null || Offer::declaredFrom($from) === Offer::declaredFrom($to)) {
                return null;
            }

            return [Offer::declaredFrom($from), Offer::declaredFrom($to)];
        }
        // Сделка — вопрос при любой схеме (16.12.2026, владелец по Tank 300 Дикальчука: у Р.О.С. «Спросить» не было, «Обновить»
        // подняло закупочную выше суммы сделки, и никто не понимал, куда вписать новую цену). Единый счёт ПРАЙМ (`Deal::hidesCost`) —
        // числами заявленной, что он видел в предложении (владелец: «закупочная изменилась, было, стало, он же видел заявленную»);
        // заявленная не сдвинулась — для него ничего не поменялось.
        if ($on->hidesCost()) {
            // Гаражная единым счётом — как было (07.12.2026): её карточка «Согласен / Отказываюсь» показывает саму закупочную.
            if ($on->isGarage()) {
                return null;
            }

            return Offer::declaredFrom($from) === Offer::declaredFrom($to) ? null : [Offer::declaredFrom($from), Offer::declaredFrom($to)];
        }

        return [$from, $to];
    }

    /** Чем для менеджера выражена перемена: цена «от» подтверждения или закупочная сделки. */
    public function shownAs(): string
    {
        return $this->bid_id !== null ? 'from' : 'cost';
    }

    /** Подпись того, что поменялось: «Цена «от»», «Закупочная». */
    public function shownLabel(): string
    {
        return ['from' => 'Цена «от»', 'cost' => 'Закупочная'][$this->shownAs()];
    }

    /** Что поменялось — словами для менеджера: «Цена «от» 900 000 → 950 000 ₽», «Закупочная 800 000 → 850 000 ₽». */
    public function phrase(): string
    {
        return $this->shownLabel().' '.Money::nums((int) $this->shown_from).' → '.Money::rub((int) $this->shown_to);
    }

    /** Что будет при отказе — словами кнопки и переспроса. */
    public function declineMeans(): string
    {
        // Тексты окна «Вы уверены?» (19.11.2026, `Warnings`; владелец: о возврате в продажу не писать).
        return $this->deal_id ? Warnings::DEAL_OFF : Warnings::BID_OFF;
    }
}
