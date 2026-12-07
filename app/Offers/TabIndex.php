<?php

namespace App\Offers;

use App\Http\Admin\OfferController;
use App\Offers\Jobs\RebuildTabIndex;
use App\Support\Memo;
use App\Support\StaffCache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Готовая раскладка вкладок — одна дверь (29.11.2026, прод пять раз упал по памяти: числа колеса и раскладки `OfferTabs`,
 * `DealTabs` гоняли условия всех вкладок по всей базе на каждое событие про предложения, у каждого сотрудника своё).
 * Теперь место машины лежит в `offer_tab_index`: читать — выборка по маленькой таблице, пересчёт — один на сервер.
 *
 * - Правила — прежние двери (`OfferController::scopeFor`, `DealTabs::compute`): индекс строится ими же, второй копии нет.
 * - Пересчёт: событие (`dirty` из `OfferTabs::forget`, `DealTabs::forget`) ставит одну задачу через 5 с — пачка событий
 *   склеивается; планировщик — раз в минуту (сроки, просрочка шага и приём меняются без событий).
 * - Своё действие — сразу: POST, что сбросил раскладку, пересчитывает её сам при первом чтении после правки (`ensure`), до
 *   своего ответа: пилюля после «Оценить» и строка во «Всех» верные.
 * - Индекса ещё нет (сразу после выкладки) — читатели считают по-старому.
 * - Модератор (07.12.2026): вкладки, где его условие не как у админа (`OfferController::MODERATOR_OWN`), лежат ещё раз видом
 *   `moder` — по `scopeFor` admin: false; остальные у него те же, что у админа. Его числа колеса — тоже из индекса: условиями
 *   по базе они шли по секунде на каждую страницу (версия индекса в ключе чисел меняется раз в минуту).
 */
final class TabIndex
{
    /** Версия раскладки в кэше; новое в составе индекса — новый ключ: пока новый не собран, читатели считают по-старому. */
    public const VERSION = 'tab-index-v2';

    private const DIRTY = 'tab-index-dirty';

    /** Раскладка сделок, пока строится индекс: предложения берут вкладки сделок из неё, а не из прежней таблицы. @var ?array<int, array{0: string, 1: bool, 2: bool, 3: bool, 4: list<string>}> */
    public static ?array $building = null;

    /** Когда индекс собран последний раз; null — ещё ни разу (читать по-старому). */
    public static function version(): ?float
    {
        self::ensure();
        $v = StaffCache::perRequest(self::VERSION, fn () => Cache::get(self::VERSION));

        return $v === null ? null : (float) $v;
    }

    public static function ready(): bool
    {
        return self::$building === null && self::version() !== null;
    }

    /** Раскладка устарела: пересчитать в фоне, а в своём POST — до ответа (`ensure`). */
    public static function dirty(): void
    {
        $now = microtime(true);
        if (! app()->runningInConsole() && ! request()->isMethodSafe()) {
            request()->attributes->set(self::DIRTY, $now);
        }
        RebuildTabIndex::dispatch($now);
    }

    /** Свой POST сбросил раскладку — пересчитать её до первого чтения после правки. */
    private static function ensure(): void
    {
        if (app()->runningInConsole() || self::$building !== null || ! ($since = request()->attributes->get(self::DIRTY))) {
            return;
        }
        request()->attributes->remove(self::DIRTY);
        try {
            self::rebuild((float) $since, wait: 10);
        } catch (LockTimeoutException) {
            // Сосед строит дольше 10 с — берём, что есть; задача из `dirty` догонит.
        }
    }

    /**
     * Собрать заново. since — правка, ради которой зовут: индекс собран после неё (соседом, пока ждали замка) — ничего не
     * делать.
     */
    public static function rebuild(?float $since = null, int $wait = 30): void
    {
        Cache::lock('tab-index', 120)->block($wait, function () use ($since) {
            if ($since !== null && ($v = Cache::get(self::VERSION)) !== null && (float) $v >= $since) {
                return;
            }
            $at = microtime(true);
            Memo::batch(function () {
                OfferTabs::reset();
                $deals = DealTabs::compute();
                self::$building = $deals;
                try {
                    $offers = OfferTabs::memberships();
                    $moder = OfferTabs::moderatorMemberships();
                    $carcade = OfferTabs::carcadeLayout();
                } finally {
                    self::$building = null;
                }
                $rows = [];
                foreach ($deals as $id => [$tab, $ours, $isCarcade, $overdue, $parts]) {
                    $rows[] = ['kind' => 'deal', 'offer_id' => $id, 'tab' => $tab, 'first' => true, 'ours' => $ours, 'carcade' => $isCarcade,
                        'overdue' => $overdue, 'parts' => $parts ? json_encode($parts) : null];
                }
                $first = [];
                foreach ($offers as [$id, $tab]) {
                    $rows[] = ['kind' => 'offer', 'offer_id' => $id, 'tab' => $tab, 'first' => ! isset($first[$id]), 'ours' => false, 'carcade' => false,
                        'overdue' => false, 'parts' => null];
                    $first[$id] = true;
                }
                foreach ($moder as [$id, $tab]) {
                    $rows[] = ['kind' => 'moder', 'offer_id' => $id, 'tab' => $tab, 'first' => false, 'ours' => false, 'carcade' => false,
                        'overdue' => false, 'parts' => null];
                }
                foreach ($carcade as $id => $tab) {
                    $rows[] = ['kind' => 'carcade', 'offer_id' => $id, 'tab' => $tab, 'first' => true, 'ours' => false, 'carcade' => true,
                        'overdue' => false, 'parts' => null];
                }
                DB::transaction(function () use ($rows) {
                    DB::table('offer_tab_index')->delete();
                    foreach (array_chunk($rows, 1000) as $chunk) {
                        DB::table('offer_tab_index')->insert($chunk);
                    }
                });
            });
            Cache::forever(self::VERSION, $at);
            OfferTabs::reset();
            if (! app()->runningInConsole()) {
                foreach (request()->attributes->keys() as $name) {
                    if (str_starts_with($name, 'tab-index')) {
                        request()->attributes->remove($name);
                    }
                }
            }
        });
    }

    /** Раскладка сделок: `offer_id` → [вкладка, наше дело, Каркаде, шаг просрочен, части долга]. @return array<int, array{0: string, 1: bool, 2: bool, 3: bool, 4: list<string>}> */
    public static function deals(): array
    {
        return self::read('deal', fn ($r) => [$r->tab, (bool) $r->ours, (bool) $r->carcade, (bool) $r->overdue, $r->parts ? json_decode($r->parts, true) : []]);
    }

    /** Первая вкладка машины по порядку колеса: `offer_id` → ключ. kind — `offer` или `carcade`. @return array<int, string> */
    public static function firsts(string $kind = 'offer'): array
    {
        return self::read($kind, fn ($r) => $r->tab, firstOnly: true);
    }

    /** Номера машин вкладки предложений подзапросом — для `whereIn('offers.id', …)`. admin — вид `scopeFor` (модератору — false). */
    public static function members(string $tab, bool $admin = true): Builder
    {
        return DB::table('offer_tab_index')->select('offer_id')->where('kind', self::kind($tab, $admin))->where('tab', $tab);
    }

    /** Вид строк вкладки: у модератора свои — только там, где его условие другое. */
    private static function kind(string $tab, bool $admin): string
    {
        return ! $admin && in_array($tab, OfferController::MODERATOR_OWN, true) ? 'moder' : 'offer';
    }

    /**
     * Сколько машин из списка в каждой вкладке предложений (любое совпадение, как числа колеса). @param list<int> $ids
     *
     * @return array<string, int>
     */
    public static function countIn(array $ids, bool $admin = true): array
    {
        if (! $ids) {
            return [];
        }

        return DB::table('offer_tab_index')->whereIntegerInRaw('offer_id', $ids)
            ->where(fn ($k) => $admin ? $k->where('kind', 'offer')
                : $k->where(fn ($o) => $o->where('kind', 'offer')->whereNotIn('tab', OfferController::MODERATOR_OWN))->orWhere('kind', 'moder'))
            ->selectRaw('tab, count(*) as n')->groupBy('tab')->pluck('n', 'tab')->map(fn ($n) => (int) $n)->all();
    }

    /** @template T @param callable(object): T $map @return array<int, T> */
    private static function read(string $kind, callable $map, bool $firstOnly = false): array
    {
        $version = self::version();

        return StaffCache::perRequest("tab-index:{$kind}:".($firstOnly ? 'first' : 'all').":{$version}", function () use ($kind, $map, $firstOnly) {
            $out = [];
            foreach (DB::table('offer_tab_index')->where('kind', $kind)->when($firstOnly, fn ($q) => $q->where('first', true))
                ->orderBy('offer_id')->get() as $row) {
                $out[(int) $row->offer_id] = $map($row);
            }

            return $out;
        });
    }
}
