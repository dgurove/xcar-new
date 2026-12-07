<?php

namespace App\Offers;

use App\Http\Admin\OfferController;
use App\Workflow\Track;
use App\Support\StaffCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * В какой вкладке «Предложений» машина — для «Всех» (16.11.2026, владелец: «группировку как по вкладкам», «в состоянии писать,
 * в какой они вкладке», «фильтр — по этому состоянию»). Правило — условия самих вкладок (`OfferController::scopeFor`, вид
 * админа) по порядку колеса: первая подошедшая решает, сделки — по `DealTabs`. Не попала никуда — «Прочее» (`other`).
 * Раскладка — раз на 30 с (`Cache`, сброс — `Nav::forgetStaffCounts`); `sql()` — она же выражением для порядка, чисел групп и
 * чипа «Вкладка».
 */
final class OfferTabs
{
    public const OTHER = 'other';

    private const CACHE = 'offer-tabs';

    /** @var array<string, mixed> выражения по нынешней раскладке (`sql`, `sinceSql`) */
    private static array $memo = [];

    /**
     * Вкладки, по которым раскладываются машины «Всех» и сводных разделов, по порядку колеса. Закупки — не предложения,
     * галерея — окно показа черновика параллельно его вкладке (16.11.2026): машина остаётся в группе своего черновика, у строки —
     * метка «в галерее»; сводные (`OfferController::SUMMARIES`) сами раскладываются по этим. «Архив» — с 17.11.2026, для
     * «Архивов»: во «Все» архивного нет по состоянию.
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_values(array_diff(array_keys(OfferController::PRESETS),
            ['all', 'purchases', 'gallery', 'interest', ...array_keys(OfferController::SUMMARIES), ...array_keys(\App\Http\Admin\PickupController::TABS)]));
    }

    /** `offer_id` → ключ вкладки. @return array<int, string> */
    public static function map(): array
    {
        // Готовая раскладка (`TabIndex`, 29.11.2026); пока её нет — по-старому.
        return TabIndex::ready() ? TabIndex::firsts()
            : StaffCache::remember(self::CACHE, 30, fn () => self::layout(fn () => Offer::query()->notEmptyDraft()));
    }

    /**
     * Подгруппы «Предложений из закупок» (24.11.2026, владелец: Каркаде «туда разными подгруппами»): машина Каркаде → вкладка,
     * где она стояла бы, не будь своей (условия вкладок без `carcadeApart`).
     *
     * @return array<int, string>
     */
    public static function carcade(): array
    {
        if (TabIndex::ready()) {
            return TabIndex::firsts('carcade');
        }

        return OfferController::carcadeId() ? StaffCache::remember(self::CACHE.':carcade', 30, fn () => self::carcadeLayout()) : [];
    }

    /** Раскладка Каркаде заново (`TabIndex::rebuild`). @return array<int, string> */
    public static function carcadeLayout(?array $ids = null): array
    {
        $id = OfferController::carcadeId();

        return $id ? OfferController::withoutApart(
            fn () => self::layout(fn () => self::base($ids)->where('offers.vendor_id', $id), [OfferController::CARCADE_TAB])) : [];
    }

    /**
     * Все вкладки, условиям которых машина подходит, по порядку колеса (`TabIndex::rebuild`: числа колеса считают любое
     * совпадение, раскладка «Всех» — первое). @return list<array{0: int, 1: string}>
     */
    public static function memberships(?array $ids = null): array
    {
        return array_map(fn ($row) => [(int) $row->id, $row->k], self::union(fn () => self::base($ids)));
    }

    /**
     * Вкладки модератора, где его условие не как у админа (`OfferController::MODERATOR_OWN`, `scopeFor` admin: false), — для
     * его чисел колеса из готовой раскладки (`TabIndex::rebuild`, 07.12.2026). @return list<array{0: int, 1: string}>
     */
    public static function moderatorMemberships(?array $ids = null): array
    {
        return array_map(fn ($row) => [(int) $row->id, $row->k],
            self::union(fn () => self::base($ids), array_values(array_diff(self::keys(), OfferController::MODERATOR_OWN)), admin: false));
    }

    /** Машины раскладки: все или только эти (`TabIndex::patch` — тронутые своим POST). @param ?list<int> $ids */
    private static function base(?array $ids): \Illuminate\Database\Eloquent\Builder
    {
        return Offer::query()->notEmptyDraft()->when($ids !== null, fn ($q) => $q->whereIntegerInRaw('offers.id', $ids));
    }

    /** @param callable(): \Illuminate\Database\Eloquent\Builder $base @param list<string> $skip @return array<int, string> */
    private static function layout(callable $base, array $skip = []): array
    {
        $out = [];
        foreach (self::union($base, $skip) as $row) {
            $out[(int) $row->id] ??= $row->k;
        }

        return $out;
    }

    /** @param callable(): \Illuminate\Database\Eloquent\Builder $base @param list<string> $skip @return list<object{id: int, k: string}> */
    private static function union(callable $base, array $skip = [], bool $admin = true): array
    {
        // Одним запросом (17.11.2026): номера всех вкладок — `union all` условий самих вкладок с порядком колеса; машина в
        // нескольких — первая по порядку, как прежде. Было ~24 выборки по одной.
        $union = null;
        foreach (array_diff(self::keys(), $skip) as $i => $key) {
            $q = OfferController::scopeFor($key, $base(), $admin)->toBase()
                ->cloneWithout(['orders', 'columns', 'limit', 'offset'])->cloneWithoutBindings(['order', 'select'])
                ->select('offers.id')->selectRaw('cast(? as text) as k, cast(? as int) as o', [$key, $i]);
            $union = $union ? $union->unionAll($q) : $q;
        }
        return $union ? DB::query()->fromSub($union, 't')->orderBy('id')->orderBy('o')->get()->all() : [];
    }

    public static function of(Offer $offer): string
    {
        return self::map()[$offer->id] ?? self::OTHER;
    }

    /**
     * Вкладка одной машины заново, мимо кэша раскладки (`Responsibility::tabsOf`: уведомление уходит сразу после шага, а кэш
     * живёт 30 с). Сделки — по кэшу `DealTabs`: для идущей сделки `Responsibility` считает её вкладку сам.
     */
    public static function fresh(Offer $offer): string
    {
        return self::layout(fn () => Offer::query()->whereKey($offer->id))[$offer->id] ?? self::OTHER;
    }

    /** Номера предложений, что раскладка кладёт в эти вкладки. @param list<string> $keys @return list<int> */
    public static function ids(array $keys): array
    {
        return array_keys(array_filter(self::map(), fn ($key) => in_array($key, $keys, true)));
    }

    public static function label(string $key): string
    {
        return OfferController::PRESETS[$key] ?? 'Прочее';
    }

    /** Ключ вкладки выражением SQL по номеру предложения (`offers.id`, у гаража — `garage_cars.offer_id`); номера — целые из своей раскладки. */
    public static function sql(string $column = 'offers.id', bool $carcade = false): string
    {
        if ($carcade) {
            return self::build(self::carcade(), $column);
        }
        // Выражение одно на раскладку: «Все» зовёт его по нескольку раз на запрос (выборка, порядок, группы, чипы, «Во
        // вкладке»). Octane живёт между запросами — сменилась раскладка (кэш 30 с), строится заново.
        $map = self::map();
        if ((self::$memo['map'] ?? null) !== $map) {
            self::$memo = ['map' => $map];
        }

        return self::$memo['sql:'.$column] ??= self::build($map, $column);
    }

    /** @param array<int, string> $map */
    private static function build(array $map, string $column): string
    {
        $by = [];
        foreach ($map as $id => $key) {
            $by[$key][] = (int) $id;
        }
        $cases = collect(self::keys())->filter(fn ($k) => isset($by[$k]))
            ->map(fn ($k) => "when {$column} in (".implode(',', $by[$k]).") then '{$k}'")->implode(' ');

        return $cases === '' ? "'".self::OTHER."'" : "(case {$cases} else '".self::OTHER."' end)";
    }

    /**
     * С какого момента машина в своей вкладке — выражением SQL по `offers` (17.11.2026, владелец: «сколько дней и часов она уже в
     * этой вкладке»): этап сделки — вход в блок шага продажи (вкладка сделки — блок, `DealTabs::BLOCKS`), гараж после сделки —
     * вход в этап гаража, «Есть подтверждения» — первое живое подтверждение, остальное — `tab_at` (`Offer::tabKeyOf`).
     */
    public static function sinceSql(): string
    {
        $sql = self::sql();

        return self::$memo['since'] ??= self::since($sql);
    }

    private static function since(string $sql): string
    {
        $deal = "(select coalesce(p.block_entered_at, p.entered_at) from offer_positions p where p.offer_id = offers.id and p.track = '".Track::Sale->value."' limit 1)";
        $whens = collect(array_keys(DealTabs::ALL))->map(fn ($k) => "when '{$k}' then {$deal}")->implode(' ');
        $garage = '(select coalesce(g.stage_at, g.taken_at) from garage_cars g where g.offer_id = offers.id limit 1)';
        $bids = "(select min(b.created_at) from bids b where b.offer_id = offers.id and b.state = '".BidState::Active->value."')";

        return 'coalesce((case '.$sql." {$whens} when 'garage' then {$garage} when 'refused' then offers.refused_at when 'bids' then {$bids} end), offers.tab_at, offers.created_at)";
    }

    /** Порядок вкладки по колесу выражением SQL: 0, 1, 2… «Прочее» — последним. */
    public static function orderSql(string $column = 'offers.id', bool $carcade = false): string
    {
        $cases = collect(self::keys())->map(fn ($k, $i) => "when '{$k}' then {$i}")->implode(' ');

        return '(case '.self::sql($column, $carcade)." {$cases} else 999 end)";
    }

    public static function forget(): void
    {
        StaffCache::bump(StaffCache::TABS);
        self::$memo = [];
        TabIndex::dirty();
    }

    /** Забыть выражения по раскладке (`TabIndex::rebuild` собрал новую). */
    public static function reset(): void
    {
        self::$memo = [];
    }
}
