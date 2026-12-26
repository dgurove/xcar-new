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
 *   своего ответа: пилюля после «Оценить» и строка во «Всех» верные. **Только тронутые машины** (`patch`, 07.12.2026, Андрей:
 *   «жму „Взять“ — ничего не происходит»; полный пересчёт до ответа стоил на проде 4 с и 800 запросов, «Взять» и «Сохранить»
 *   шли по 5 с): чьи модели запрос записал (`touch` из `eloquent.saved/deleted`, машина и сделка адреса) — их строки заново,
 *   остальное — как лежит; полный пересчёт — задачей через 5 с, как и был. Тронутых не узнать или их больше `PATCH_MAX` — полный.
 * - Долгий счёт — без общего замка (26.12.2026): полный пересчёт с задачами держал `tab-index` около 7 с, и каждое сохранение
 *   (приём, цена, «Взять», данные договора) в эти секунды ждало его до ответа, на проде до 10 с. Пересчёты стоят друг за другом под
 *   своим замком (`BUILD`), а `tab-index` берут только на запись; машины, что за время счёта пересчитал чей-то POST (`PATCHED`), полный
 *   не трогает: их строки свежее.
 * - Индекса ещё нет (сразу после выкладки) — читатели считают по-старому.
 * - Модератор (07.12.2026): вкладки, где его условие не как у админа (`OfferController::MODERATOR_OWN`), лежат ещё раз видом
 *   `moder` — по `scopeFor` admin: false; остальные у него те же, что у админа. Его числа колеса — тоже из индекса: условиями
 *   по базе они шли по секунде на каждую страницу (версия индекса в ключе чисел меняется раз в минуту).
 */
final class TabIndex
{
    /** Версия раскладки в кэше; новое в составе индекса — новый ключ: пока новый не собран, читатели считают по-старому. */
    public const VERSION = 'tab-index-v2';

    /** Когда собран полный индекс (`rebuild`): задача после правки, собранной до неё, — пропуск. Правка части (`patch`) его не двигает. */
    private const FULL = 'tab-index-full';

    private const DIRTY = 'tab-index-dirty';

    /** Замок полного пересчёта: два сразу не считаем. */
    private const BUILD = 'tab-index-build';

    /** Когда машину пересчитал свой POST (`patch`): id → время. Полный, начатый раньше, её строк не перезаписывает. */
    private const PATCHED = 'tab-index-patched';

    /** Дольше полный пересчёт не живёт (`BUILD` держится столько же) — старше отметки не нужны. */
    private const BUILD_TTL = 120;

    private const TOUCHED = 'tab-index-touched';

    /** Больше тронутых машин — полный пересчёт: выборки по списку номеров дороже одной общей. */
    private const PATCH_MAX = 100;

    /** Раскладка сделок, пока строится индекс: предложения берут вкладки сделок из неё, а не из прежней таблицы. @var ?array<int, array{0: string, 1: bool, 2: bool, 3: bool, 4: list<string>}> */
    public static ?array $building = null;

    /** Когда индекс собран последний раз; null — ещё ни разу (читать по-старому). */
    public static function version(): ?float
    {
        self::ensure();
        $v = StaffCache::perRequest(self::VERSION, fn () => Cache::get(self::VERSION));

        return $v === null ? null : (float) $v;
    }

    /** Полный индекс собран не раньше `$seconds` назад (`tabs:index` по расписанию его тогда не повторяет). */
    public static function fresh(int $seconds): bool
    {
        return ($v = Cache::get(self::FULL)) !== null && (float) $v >= microtime(true) - $seconds;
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
        $ids = self::touched();
        try {
            $ids !== null ? self::patch($ids, (float) $since) : self::rebuild((float) $since, wait: 10);
        } catch (LockTimeoutException) {
            // Сосед строит дольше 10 с — берём, что есть; задача из `dirty` догонит.
        }
    }

    /**
     * Конец изменяющего запроса (`RequestHandled`): раскладку сбросили, а до ответа её никто не прочёл («Принять» отвечает
     * редиректом, не считая чисел) — тронутые машины заново сейчас, чтобы экран после редиректа был верным. Какие — не узнать:
     * полный пересчёт до ответа не делаем, его догонит задача через 5 с.
     */
    public static function flush(): void
    {
        if (app()->runningInConsole() || ! ($since = request()->attributes->get(self::DIRTY))) {
            return;
        }
        request()->attributes->remove(self::DIRTY);
        if (($ids = self::touched()) === null) {
            return;
        }
        try {
            self::patch($ids, (float) $since);
        } catch (LockTimeoutException) {
            // Сосед строит полный индекс дольше 10 с — его и возьмём.
        }
    }

    /**
     * Собрать заново. since — правка, ради которой зовут: индекс собран после неё (соседом, пока ждали замка) — ничего не
     * делать.
     */
    public static function rebuild(?float $since = null, int $wait = 30): void
    {
        Cache::lock(self::BUILD, self::BUILD_TTL)->block($wait, function () use ($since) {
            if ($since !== null && ($v = Cache::get(self::FULL)) !== null && (float) $v >= $since) {
                return;
            }
            $at = microtime(true);
            Memo::batch(function () use ($at) {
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
                $rows = self::rowsOf($deals, $offers, $moder, $carcade);
                self::exclusive(function () use ($rows, $at) {
                    $skip = self::patchedSince($at);
                    $rows = $skip ? array_values(array_filter($rows, fn ($r) => ! isset($skip[(int) $r['offer_id']]))) : $rows;
                    DB::transaction(function () use ($rows, $skip) {
                        DB::table('offer_tab_index')->when($skip, fn ($q) => $q->whereIntegerNotInRaw('offer_id', array_keys($skip)))->delete();
                        foreach (array_chunk($rows, 1000) as $chunk) {
                            DB::table('offer_tab_index')->insert($chunk);
                        }
                    });
                    // Версия — время записи, а не начала счёта: числа, посчитанные за это время по прежним строкам, устарели.
                    Cache::forever(self::FULL, $at);
                    Cache::forever(self::VERSION, microtime(true));
                });
            });
            self::settled();
            // Задачи — из только что собранной раскладки (13.12.2026, `App\Tasks\Sync`), под замком пересчёта; общий берут на запись сами.
            \App\Tasks\Sync::full();
        });
    }

    /** Короткая запись раскладки или задач: одна за другой. @template T @param callable(): T $write @return T */
    public static function exclusive(callable $write, int $wait = 30): mixed
    {
        return Cache::lock('tab-index', 60)->block($wait, $write);
    }

    /** Машины, что свой POST пересчитал после `$at`: у того, кто считал с `$at`, они уже старые. Звать внутри `exclusive`. @return array<int, true> */
    public static function patchedSince(float $at): array
    {
        return array_map(fn () => true, array_filter(Cache::get(self::PATCHED, []), fn ($t) => $t >= $at));
    }

    /**
     * Строки только этих машин заново (свой POST, `ensure`): сделки и вкладки — теми же дверьми, что полный пересчёт, по списку
     * номеров; раскладка остальных сделок — из индекса (вкладкам предложений нужна вся, `DealTabs::raw`). @param list<int> $ids
     */
    public static function patch(array $ids, float $since): void
    {
        self::exclusive(function () use ($ids, $since) {
            // Полный собран после правки — строки в нём уже верные, а задачи он сверяет следом, без этого замка: их — всё равно сейчас.
            $full = ($v = Cache::get(self::FULL)) !== null && (float) $v >= $since;
            $full || Memo::batch(function () use ($ids) {
                OfferTabs::reset();
                $deals = DealTabs::compute($ids);
                $all = [];
                foreach (DB::table('offer_tab_index')->where('kind', 'deal')->whereIntegerNotInRaw('offer_id', $ids)->get() as $r) {
                    $all[(int) $r->offer_id] = [$r->tab, (bool) $r->ours, (bool) $r->carcade, (bool) $r->overdue, $r->parts ? json_decode($r->parts, true) : [], $r->todo ? json_decode($r->todo, true) : null];
                }
                self::$building = $deals + $all;
                try {
                    $offers = OfferTabs::memberships($ids);
                    $moder = OfferTabs::moderatorMemberships($ids);
                    $carcade = OfferTabs::carcadeLayout($ids);
                } finally {
                    self::$building = null;
                }
                $rows = self::rowsOf($deals, $offers, $moder, $carcade);
                DB::transaction(function () use ($ids, $rows) {
                    DB::table('offer_tab_index')->whereIntegerInRaw('offer_id', $ids)->delete();
                    foreach (array_chunk($rows, 1000) as $chunk) {
                        DB::table('offer_tab_index')->insert($chunk);
                    }
                });
            });
            // Полного ещё не было (сразу после выкладки) — готовым индекс не объявляем: в нём только эти машины.
            if (! $full && Cache::get(self::VERSION) !== null) {
                Cache::forever(self::VERSION, microtime(true));
            }
            self::settled();
            // Задачи тронутых машин — до ответа: строка ушла из «Мои», окно перешло к следующей (`App\Tasks\Sync`).
            \App\Tasks\Sync::only($ids);
            // Отметка — в конце: полный пересчёт, начатый до этой минуты, мог прочесть машину прежней.
            $done = microtime(true);
            Cache::put(self::PATCHED, array_fill_keys($ids, $done) + array_filter(Cache::get(self::PATCHED, []), fn ($t) => $t >= $done - self::BUILD_TTL), self::BUILD_TTL);
        }, 10);
    }

    /** Строки таблицы из раскладок. @return list<array<string, mixed>> */
    private static function rowsOf(array $deals, array $offers, array $moder, array $carcade): array
    {
        $rows = [];
        foreach ($deals as $id => $deal) {
            [$tab, $ours, $isCarcade, $overdue, $parts] = $deal;
            $rows[] = ['kind' => 'deal', 'offer_id' => $id, 'tab' => $tab, 'first' => true, 'ours' => $ours, 'carcade' => $isCarcade,
                'overdue' => $overdue, 'parts' => $parts ? json_encode($parts) : null, 'todo' => ! empty($deal[5]) ? json_encode($deal[5], JSON_UNESCAPED_UNICODE) : null];
        }
        $first = [];
        foreach ($offers as [$id, $tab]) {
            $rows[] = ['kind' => 'offer', 'offer_id' => $id, 'tab' => $tab, 'first' => ! isset($first[$id]), 'ours' => false, 'carcade' => false,
                'overdue' => false, 'parts' => null, 'todo' => null];
            $first[$id] = true;
        }
        foreach ($moder as [$id, $tab]) {
            $rows[] = ['kind' => 'moder', 'offer_id' => $id, 'tab' => $tab, 'first' => false, 'ours' => false, 'carcade' => false,
                'overdue' => false, 'parts' => null, 'todo' => null];
        }
        foreach ($carcade as $id => $tab) {
            $rows[] = ['kind' => 'carcade', 'offer_id' => $id, 'tab' => $tab, 'first' => true, 'ours' => false, 'carcade' => true,
                'overdue' => false, 'parts' => null, 'todo' => null];
        }

        return $rows;
    }

    /** Индекс собран: выражения по прежнему забыть, метки запроса снять. */
    private static function settled(): void
    {
        OfferTabs::reset();
        if (! app()->runningInConsole()) {
            foreach (request()->attributes->keys() as $name) {
                if (str_starts_with($name, 'tab-index')) {
                    request()->attributes->remove($name);
                }
            }
        }
    }

    /**
     * Запрос записал модель (`eloquent.saved/deleted`, AppServiceProvider): запомнить, чью машину это может переложить. Только
     * в изменяющем запросе сотрудника — очередь и консоль считают полный индекс.
     */
    public static function touch(mixed $model): void
    {
        if (! $model instanceof \Illuminate\Database\Eloquent\Model || app()->runningInConsole() || request()->isMethodSafe()) {
            return;
        }
        $set = request()->attributes->get(self::TOUCHED, []);
        if ($set === false) {
            return;
        }
        $attrs = $model->getAttributes();
        $ids = match (true) {
            $model instanceof Offer => [$model->getKey()],
            $model instanceof Deal => [$model->offer_id],
            isset($attrs['offer_id']) => [$attrs['offer_id']],
            isset($attrs['deal_id']) => [Deal::whereKey($attrs['deal_id'])->value('offer_id')],
            isset($attrs['car_id']) => Offer::where('car_id', $attrs['car_id'])->pluck('id')->all(),
            default => [],
        };
        foreach ($ids as $id) {
            if ($id) {
                $set[(int) $id] = true;
            }
        }
        request()->attributes->set(self::TOUCHED, count($set) > self::PATCH_MAX ? false : $set);
    }

    /** Тронутые запросом машины (и машина или сделка из адреса); не узнать или слишком много — null: полный пересчёт. @return ?list<int> */
    private static function touched(): ?array
    {
        $set = request()->attributes->get(self::TOUCHED, []);
        if ($set === false) {
            return null;
        }
        $route = request()->route();
        foreach (['offer', 'deal'] as $name) {
            $p = $route?->parameter($name);
            $id = $p instanceof Offer ? $p->getKey() : ($p instanceof Deal ? $p->offer_id : null);
            if ($id) {
                $set[(int) $id] = true;
            }
        }

        return $set && count($set) <= self::PATCH_MAX ? array_keys($set) : null;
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
