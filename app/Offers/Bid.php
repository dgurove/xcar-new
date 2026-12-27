<?php

namespace App\Offers;

use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Actions\SyncViewers;
use App\Purchases\Car as PurchaseCar;
use App\Support\FastAttributes;
use App\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Цена менеджера за машину. Подтверждение продажи (`offer_id`) или — вид `BidKind::Purchase`, с 29.10.2026 — цена за лот
 * закупки (`purchase_car_id`, предложения у неё нет): одна сущность «менеджер называет цену за машину» на обе дорожки.
 * Закупочные из подтверждений продажи прячет глобальное условие `SALE`; их связь — `Purchases\Car::bids`, по номеру —
 * `Bid::price`.
 */
#[Fillable(['offer_id', 'purchase_car_id', 'user_id', 'placed_by', 'kind', 'amount', 'comment', 'state', 'decided_at', 'decided_by', 'cost',
    'counter_amount', 'counter_comment', 'counter_by', 'counter_at', 'counter_state', 'counter_remind_at', 'extra_picks', 'ours', 'revised_at'])]
class Bid extends Model
{
    use FastAttributes;

    /**
     * Подтверждение появилось, отозвано, отклонено, принято — строка предложения переезжает между «Опубликованными», «Приём
     * закрыт» и «Есть подтверждения» (18.10.2026: отзыв и отказ внесённому сотрудником событий не слали, строка висела).
     * После коммита — `Publisher`.
     */
    public const SALE = 'sale';

    protected static function booted(): void
    {
        static::addGlobalScope(self::SALE, fn (Builder $q) => $q->whereNotNull('bids.offer_id'));
        static::saved(function (self $bid) {
            if (! $bid->offer_id) {
                return;
            }
            if (($bid->wasRecentlyCreated || $bid->wasChanged(['state', 'amount', 'kind', 'counter_state'])) && ($n = Offer::whereKey($bid->offer_id)->value('number'))) {
                app(Publisher::class)->rowsSoon(Topics::STAFF, ['/offers' => [$n]]);
            }
            // Подтверждение снимает тревогу «нет покупателя» (`Binding`), отзыв — возвращает. Волны показа — тоже: есть живое
            // подтверждение — следующие волны держатся, ушло — открываются по прежнему расписанию (`SyncViewers`, 07.11.2026).
            if ($bid->wasRecentlyCreated || $bid->wasChanged('state')) {
                $offer = Offer::find($bid->offer_id);
                Binding::touch($offer);
                $offer && app(SyncViewers::class)($offer);
            }
        });
    }

    protected function casts(): array
    {
        return ['state' => BidState::class, 'kind' => BidKind::class, 'amount' => 'int', 'cost' => 'int', 'decided_at' => 'datetime',
            'counter_amount' => 'int', 'counter_at' => 'datetime', 'counter_state' => CounterState::class, 'counter_remind_at' => 'datetime', 'revised_at' => 'datetime',
            'extra_picks' => 'array', 'ours' => 'bool'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Лот закупки, за который названа цена (вид `Purchase`). */
    public function purchaseCar(): BelongsTo
    {
        return $this->belongsTo(PurchaseCar::class, 'purchase_car_id');
    }

    /** Цена за лот закупки по номеру (выбрать, отменить выбор, отозвать) — иначе 404. */
    public static function price(int|string $id): self
    {
        return self::withoutGlobalScope(self::SALE)->where('kind', BidKind::Purchase)->findOrFail((int) $id);
    }

    public function counterBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counter_by');
    }

    /**
     * Контрпредложение ждёт ответа менеджера. Подтверждение заменили, отозвали, отклонили или приняли — контр гаснет сам:
     * отдельно его не снимаем.
     */
    public function hasPendingCounter(): bool
    {
        return $this->counter_state === CounterState::Pending && $this->state === BidState::Active;
    }

    /**
     * Согласился на нашу цену и ждёт «Принять» (24.12.2026, `AnswerCounter`): сам менеджер её уже не меняет и не отзывает, решение за
     * админом.
     */
    public function agreed(): bool
    {
        return $this->counter_state === CounterState::Accepted && $this->state === BidState::Active && ! $this->isGarage();
    }

    /**
     * Предложения, где менеджер согласился на нашу цену, а сделки ещё нет: первая группа «Есть подтверждения» и срочная задача
     * (`Sources\AgreedBids`) — одним условием. Письма поставщика, без которого сделку не отдают, ещё нет — не она (27.12.2026,
     * `SupplierLetterWait::OFFER_SQL`): ждём поставщика.
     */
    public const AGREED_SQL = "(offers.state in ('open', 'draft', 'gallery') and exists (select 1 from bids ab where ab.offer_id = offers.id and ab.state = 'active'"
        ." and ab.counter_state = 'accepted' and ab.kind <> 'garage') and not exists (select 1 from deals ad where ad.offer_id = offers.id and ad.closed_at is null and not ad.parallel) and not ".SupplierLetterWait::OFFER_SQL.')';

    /**
     * Отказался от контрпредложения — админу «отказался от N» в строке. Отказ снимает подтверждение (`AnswerCounter`: Withdrawn) —
     * до 24.11.2026 тут ждали Active, и строка говорила голое «отозвано».
     */
    public function counterDeclined(): bool
    {
        return $this->counter_state === CounterState::Declined && in_array($this->state, [BidState::Active, BidState::Withdrawn], true);
    }

    /** Цена до нашего контрпредложения, когда он на него согласился (`amount` уже его): последняя поданная, из «Истории». */
    public function amountBeforeCounter(): ?int
    {
        if ($this->counter_state !== CounterState::Accepted) {
            return null;
        }
        $was = OfferEvent::where('offer_id', $this->offer_id)->where('type', OfferEventType::BidPlaced)
            ->where('payload->bid_id', $this->id)->reorder()->orderByDesc('id')->first()?->payload;

        return isset($was['amount']) && (int) $was['amount'] !== (int) $this->amount ? (int) $was['amount'] : null;
    }

    /** Кто внёс за менеджера (`PlaceBidFor`), у обычного подтверждения — никто. */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by');
    }

    public function byStaff(): bool
    {
        return $this->placed_by !== null;
    }

    /**
     * «Себе» (08.12.2026, владелец: «подтверждение на себя, чтобы висело одним из подтверждений с возможностью принять»): берём мы
     * сами — в гараж («Взяли под себя») или своему покупателю (сделка `via = own`). `user_id` — кто внёс, а не держатель: ему ничего
     * не шлём, машину ему не показываем, контрпредложений и вопросов о цене у такого нет. Принять — `Give` без менеджера.
     */
    public function isOurs(): bool
    {
        return (bool) $this->ours;
    }

    /** Кто в строке подтверждения: менеджер или «Себе». */
    public function holderName(): string
    {
        return $this->isOurs() ? self::OURS : (string) $this->user?->shortName();
    }

    public const OURS = 'Себе';

    /** Подтверждения менеджеров, без «Себе»: кому слать, показывать машину, задавать вопросы. */
    public function scopeOfManagers(Builder $q): Builder
    {
        return $q->where('bids.ours', false);
    }

    /** «В гараж»: без цены, менеджер забирает машину себе на подготовку. */
    public function isGarage(): bool
    {
        return $this->kind === BidKind::Garage;
    }

    /** Закупочная, с которой менеджер подтверждал, — она закрепится в сделке (15.10.2026); старым — как у продажи сейчас. */
    public function frozenCost(): ?int
    {
        return $this->cost ?? $this->offer->floor_price;
    }
}
