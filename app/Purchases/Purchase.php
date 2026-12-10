<?php

namespace App\Purchases;

use App\Offers\BidState;
use App\Support\FastAttributes;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['number', 'title', 'supplier', 'vendor_id', 'state', 'offers_close_at', 'hide_priced', 'source_file', 'imported_at', 'imported_by'])]
class Purchase extends Model
{
    use FastAttributes;

    protected function casts(): array
    {
        return ['state' => PurchaseState::class, 'offers_close_at' => 'datetime', 'imported_at' => 'datetime', 'hide_priced' => 'bool'];
    }

    public function getRouteKeyName(): string
    {
        return 'number';
    }

    public function cars(): HasMany
    {
        return $this->hasMany(Car::class);
    }

    /** Вендор поставщика: он же вендор предложений, в которые уходят строки контрпредложения. */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /** Машины, которые видит витрина: опубликованные и, если так решено в закупке, ещё без нашей цены. */
    public function carsOnSite(): HasMany
    {
        return $this->cars()->whereDoesntHave('offer')->where('is_published', true)->when($this->hide_priced, fn ($q) => $q->whereNull('price_final'));
    }

    public function showsOnSite(Car $car): bool
    {
        return ! $car->offer && $car->is_published && ! ($this->hide_priced && $car->price_final !== null);
    }

    /** Наружу — номер, группа и месяц: по названию с именем лизинговой компании покупатель уйдёт искать те же машины у неё. */
    public function publicTitle(?Group $group = null): string
    {
        return "Закупка № {$this->number}".($group ? ' '.$group->label() : '').', '.mb_strtolower($this->created_at->translatedFormat('F Y'));
    }

    /** Категории закупки, открытые этому человеку: без запрещённых ему и без пустых. */
    public function kindsFor(?User $user): array
    {
        $hidden = Restriction::hiddenFor($user);
        $present = Car::kindsIn($this->carsOnSite()->getQuery());

        return array_values(array_filter($present, fn (Kind $k) => ! in_array($k->value, $hidden, true)));
    }

    /**
     * Карточки закупки на витрине — по одной на группу, в которой человеку что-то открыто.
     * Названо — его собственными ценами: закупка у каждого своя.
     *
     * @return list<PurchaseCard>
     */
    public function cardsFor(?User $user): array
    {
        $kinds = $this->kindsFor($user);
        $cards = [];
        foreach (Group::cases() as $group) {
            $in = array_values(array_filter($kinds, fn (Kind $k) => Group::of($k) === $group));
            if (! $in) {
                continue;
            }
            $cars = $this->carsOnSite()->ofKind($in);
            $rated = $user ? (clone $cars)->whereHas('bids', fn ($o) => $o->where('user_id', $user->id)->whereIn('state', [BidState::Active, BidState::Accepted]))->count() : 0;
            $cards[] = new PurchaseCard($this, $group, $cars->count(), $rated);
        }

        return $cards;
    }

    /**
     * Сколько карточек на витрине — число для таб-бара: группы, в которых человеку что-то открыто, по открытым
     * закупкам. Одним запросом, без подсчёта «названо» — `showcase` на это тратил по три запроса на закупку.
     */
    public static function cardCount(?User $user): int
    {
        $hidden = Restriction::hiddenFor($user);
        $open = self::where('state', PurchaseState::Open)->get(['id', 'hide_priced']);

        return $open->sum(fn (self $p) => collect(Car::kindsIn($p->carsOnSite()->getQuery()))
            ->reject(fn (Kind $k) => in_array($k->value, $hidden, true))
            ->map(fn (Kind $k) => Group::of($k)->value)->unique()->count());
    }

    /** @return list<PurchaseCard> */
    public static function showcase(?User $user): array
    {
        return self::where('state', PurchaseState::Open)->orderByDesc('number')->get()
            ->flatMap(fn (self $p) => $p->cardsFor($user))->values()->all();
    }

    /**
     * Числа вкладки «Закупка» менеджера (10.12.2026): машины открытых закупок, что ему видны, и сколько из них ещё без его
     * цены (пока идёт приём). Двумя запросами на человека — `Nav` держит их в своём кэше сайта; нет открытых — ничего.
     *
     * @return array{total: int, left: int}|null
     */
    public static function siteNumbers(User $user): ?array
    {
        $open = self::where('state', PurchaseState::Open)->get(['id', 'number', 'hide_priced', 'offers_close_at', 'state']);
        if ($open->isEmpty()) {
            return null;
        }
        $hidden = Restriction::hiddenFor($user);
        $lots = fn () => Car::query()->where(fn ($q) => $open->each(fn (self $p) => $q->orWhere(fn ($w) => $w->where('purchase_cars.purchase_id', $p->id)
            ->when($p->hide_priced, fn ($h) => $h->whereNull('purchase_cars.price_final')))))
            ->whereDoesntHave('offer')->where('is_published', true)->notOfKind($hidden);
        $total = $lots()->count();
        if ($total === 0) {
            return null;
        }
        $accepting = $open->filter->acceptsOffers()->pluck('id');
        $left = $accepting->isEmpty() ? 0 : $lots()->whereIn('purchase_cars.purchase_id', $accepting)
            ->whereDoesntHave('bids', fn ($b) => $b->where('user_id', $user->id)->whereIn('state', [BidState::Active, BidState::Accepted]))->count();

        return ['total' => $total, 'left' => $left];
    }

    /** Открытая закупка, которую человек увидит во вкладке «Закупка»: самая новая, где ему что-то видно. */
    public static function currentFor(?User $user): ?self
    {
        return collect(self::showcase($user))->first()?->purchase;
    }

    public function acceptsOffers(): bool
    {
        return $this->state === PurchaseState::Open && (! $this->offers_close_at || $this->offers_close_at->isFuture());
    }

    /** Открыта, но срок прошёл: приём закрыт сам собой, «+15 мин / +1 ч» открывают заново. */
    public function closed(): bool
    {
        return $this->state === PurchaseState::Open && $this->offers_close_at?->isPast() === true;
    }

    public static function nextNumber(): int
    {
        return (int) (self::max('number') ?? 0) + 1;
    }
}
