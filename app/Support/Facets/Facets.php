<?php

namespace App\Support\Facets;

use App\Support\Detail;
use App\Support\Plural;
use App\Support\Portion;
use App\Support\Sort;
use App\Support\ListPrefs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Чипы фильтров списка (03.10.2026, владелец: «текстовое поле — жалкое подобие фильтра»). Контроллер объявляет чипы,
 * отдаёт базовый запрос (пресет уже наложен) в apply(), вид рисует ряд `x-ui.facets`. В шторке чипа — только то, что
 * есть в списке с прочими чипами, числом справа; «Показать N» спрашивает число тем же адресом с заголовком `X-Count`.
 * Поиск (`q`) идёт мимо чипов: пока он набран, apply() ничего не сужает. Живёт один запрос — статики нет (Octane).
 */
final class Facets
{
    /** @var array<string, Facet> */
    private array $facets = [];

    private ?Builder $base = null;

    private ?Builder $applied = null;

    private string $countExpr = 'count(*)';

    private ?Collection $chips = null;

    private ?int $total = null;

    private ?string $path = null;

    private bool $always = false;

    /** @var array<string, list<string>> исключение, развёрнутое в варианты (для своего условия `apply`) */
    private array $resolved = [];

    /** @var array<string, string>|null значения чипов на момент выборки */
    private ?array $state = null;

    /**
     * @var array<string, string> умолчание экрана, которого нет в адресе («Кроме Каркаде» у предложений CRM): действует, пока
     * ключа нет в адресе, в ссылки не едет, «Фильтр N» его не считает, окно «Фильтр» показывает его выбранным (17.11.2026: прежде
     * контроллер ставил его в адрес и снимал до вида — окно, нарисованное страницей, видело «Все», и первое же «Показать» писало
     * `vendor=` в память — Каркаде возвращались насовсем).
     */
    private array $implied = [];

    /** @var \Illuminate\Support\Collection<int, SavedFilter>|null */
    private ?Collection $savedFilters = null;

    /** Список сохранённых фильтров (`SavedFilter::list`) — у шапки вкладок колеса «Предложений»; пусто — сохранения нет. */
    public ?string $saved = null;

    /** Сортировка экрана (`sorted`) — в окне «Фильтр» первой строкой. */
    public ?Sort $sort = null;

    private string $sortParam = 'sort';

    /** @var list<array{0: string, 1: string, 2: bool, 3?: string}> */
    private array $sortToggles = [];

    public function __construct(private Request $request, public string $list, Facet ...$facets)
    {
        foreach ($facets as $f) {
            $this->facets[$f->key] = $f;
        }
    }

    public static function for(Request $request, string $list, Facet ...$facets): self
    {
        return new self($request, $list, ...$facets);
    }

    /** Чипы видны всегда, даже с одним вариантом: у вкладок с парой строк фильтр иначе пропадал, и неясно, почему
     * строк мало (владелец 05.10.2026, предложения CRM). Без вариантов и выбора чипа всё равно нет. */
    public function always(): self
    {
        $this->always = true;

        return $this;
    }

    /** Умолчание экрана для ключа, пока его нет в адресе (`$implied`). */
    public function implied(string $key, string $value): self
    {
        $this->implied[$key] = $value;
        $this->chips = null;

        return $this;
    }

    /** Значение ключа стоит как умолчание экрана — в адресе его нет или там ровно оно. */
    public function isImplied(string $key): bool
    {
        return isset($this->implied[$key]) && $this->raw($key) === $this->implied[$key];
    }

    /** Значение чипа: из адреса, иначе умолчание экрана. */
    private function raw(string $key): mixed
    {
        return $this->request->query->has($key) ? $this->request->query($key) : ($this->implied[$key] ?? null);
    }

    /** Сохранённые фильтры человека для окна и кнопки «Фильтр» — один запрос на запрос. @return Collection<int, SavedFilter> */
    public function savedFilters(): Collection
    {
        $user = $this->request->user();

        return $this->savedFilters ??= $this->saved && $user ? SavedFilter::of($user, $this->saved) : collect();
    }

    /**
     * Что сейчас на экране для сравнения с сохранённым фильтром (`SavedFilter::matches`): вкладка и прочие параметры адреса, кроме
     * того, что в сохранённый не идёт (`SavedFilter::DROP`: вид, страница, поиск…), и все чипы на момент выборки.
     *
     * @return array<string, string>
     */
    public function current(): array
    {
        $carry = collect($this->request->query())->except([...$this->keys(), ...SavedFilter::DROP])->filter(fn ($v) => is_string($v) && $v !== '')->all();

        return [...$carry, ...$this->state()];
    }

    /** Открытый сохранённый фильтр — тот, чей выбор совпадает с экраном. */
    public function savedHere(): ?SavedFilter
    {
        $current = $this->current();

        return $this->savedFilters()->first(fn (SavedFilter $f) => $f->matches($current));
    }

    /** Окно «Фильтр» во фрейме карточки (`x-ui.detail`, 17.11.2026). */
    public function panel(): View
    {
        return view('ui.filter-body', ['facets' => $this, 'pane' => null]);
    }

    /** Сохранённые фильтры человека в окне «Фильтр» — общий список колеса (`offers`). */
    public function saving(string $list): self
    {
        $this->saved = $list;

        return $this;
    }

    /** Есть ли переключатели шапки вкладки: тогда остальные чипы — только в окне «Фильтр». */
    public function quick(): bool
    {
        return array_any($this->facets, fn (Facet $f) => $f->quick);
    }

    /**
     * Сортировка экрана — первой строкой окна «Фильтр» (21.12.2026, владелец: Андрей путает фильтр и сортировку, «в фильтрах
     * добавить строку „Сортировать по“»; по снимкам выбран вариант В — строкой, как параметры, экран выбора в том же окне).
     * Ставит контроллер до `apply` — окно рисуется там же; `toggles` — переключатели вида рядом с сортировкой («По парковкам»):
     * [подпись, адрес, включён, смысл значка].
     *
     * @param  list<array{0: string, 1: string, 2: bool, 3?: string}>  $toggles
     */
    public function sorted(Sort $sort, string $param = 'sort', array $toggles = []): self
    {
        [$this->sort, $this->sortParam, $this->sortToggles] = [$sort, $param, $toggles];

        return $this;
    }

    public function sortParam(): string
    {
        return $this->sortParam;
    }

    /** @return list<array{0: string, 1: string, 2: bool, 3?: string}> */
    public function sortToggles(): array
    {
        return $this->sortToggles;
    }

    /** Сортировка не по умолчанию — она тоже «включено» у кнопки «Фильтр». */
    public function sortOn(): bool
    {
        return $this->sort !== null && ! $this->sort->isDefault();
    }

    /** Сколько чипов выбрано не по умолчанию. */
    public function activeCount(): int
    {
        return count(array_filter($this->keys(), fn ($k) => $this->on($k) !== $this->facets[$k]->byDefault && ! $this->isImplied($k)));
    }

    /** Число на кнопке «Фильтр»: чипы и сортировка не по умолчанию (`active` и «По фильтру ничего» сортировку не считают). */
    public function buttonCount(): int
    {
        return $this->activeCount() + ($this->sortOn() ? 1 : 0);
    }

    /**
     * Значения всех чипов списка как в адресе — для сохранённого фильтра: пустое значение — явно, чтобы память `ListPrefs` не
     * подмешалась. Снимок — на момент выборки (умолчание «Кроме Каркаде» контроллер потом снимает из адреса).
     *
     * @return array<string, string>
     */
    public function state(): array
    {
        return $this->state ?? $this->snapshot();
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        return collect($this->keys())->mapWithKeys(fn ($k) => [$k => is_string($v = $this->raw($k)) ? $v : ''])->all();
    }

    /** @return array<string, Facet> */
    public function all(): array
    {
        return $this->facets;
    }

    /** Адрес списка, если экран другой (чаты: справа открыт чат, а фильтр — у списка). */
    public function at(string $path): self
    {
        $this->path = $path;

        return $this;
    }

    public function action(): string
    {
        return $this->path ?? '/'.ltrim($this->request->path(), '/');
    }

    /** Что считать строкой списка — у почты дело, а не ветка. */
    public function countBy(string $expr): self
    {
        $this->countExpr = $expr;

        return $this;
    }

    /** @return list<string> ключи адреса — ListPrefs их помнит */
    public function keys(): array
    {
        return array_keys($this->facets);
    }

    public function has(string $key): bool
    {
        return isset($this->facets[$key]);
    }

    public function searching(): bool
    {
        $q = $this->request->query('q');

        return is_string($q) && trim($q) !== '';
    }

    /** Исключённое (`?vendor=!22`) или null — выбор обычный. @return list<string>|null */
    public function excluded(string $key): ?array
    {
        $raw = $this->raw($key);
        if (! is_string($raw) || ! str_starts_with($raw, '!') || ! isset($this->facets[$key]) || $this->facets[$key]->toggle || $this->facets[$key]->single || $this->facets[$key]->dates || $this->facets[$key]->range) {
            return null;
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', substr($raw, 1))), fn ($v) => $v !== '')));
    }

    /** @return list<string> выбранное; у исключения — все варианты списка, кроме исключённых */
    public function selected(string $key): array
    {
        $raw = $this->raw($key);
        if (($this->facets[$key] ?? null)?->byDefault) {
            return $raw === '0' ? [] : ['1'];
        }
        if (! is_string($raw) || $raw === '' || ! isset($this->facets[$key])) {
            return [];
        }
        if (($out = $this->excluded($key)) !== null) {
            return $out === [] || $this->base === null ? [] : $this->resolved[$key] ??= array_values(array_diff(
                array_map('strval', array_keys($this->facets[$key]->counts(clone $this->base, $this->countExpr))), $out));
        }
        if ($this->facets[$key]->toggle) {
            return $raw === '0' ? [] : ['1'];
        }
        if ($this->facets[$key]->dates) {
            return Facet::period($raw) ? [$raw] : [];
        }
        if ($this->facets[$key]->range) {
            return Facet::bounds($raw) ? [$raw] : [];
        }
        if ($this->facets[$key]->single) {
            return $raw === $this->facets[$key]->default ? [] : [$raw];
        }

        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== '')));
    }

    public function on(string $key): bool
    {
        return $this->excluded($key) !== null || $this->selected($key) !== [];
    }

    /** Выбрано не по умолчанию: включённый сам «Не просмотренные» — не выбор, «Сбросить» из-за него нет. */
    public function active(): bool
    {
        return $this->activeCount() > 0;
    }

    /**
     * Сузить запрос списка выбранным. Запрос «сколько будет» (`X-Count`) отвечает здесь же числом — до страниц,
     * подгрузок и счётчиков пилюль.
     */
    public function apply(Builder|Relation $q): Builder|Relation
    {
        $b = $q instanceof Relation ? $q->getQuery() : $q;
        $this->base = clone $b;
        foreach ($this->facets as $key => $f) {
            if ($this->narrows($key)) {
                $this->narrow($b, $key, $f);
            }
        }
        $this->applied = clone $b;
        $this->state = $this->snapshot();
        // Окно «Фильтр» (`?peek=filter`, `Detail::FILTER`) рисует шелл по этой выборке — `Detail::html`.
        $this->request->attributes->set(self::class, $this);
        if ($this->request->headers->has('X-Count')) {
            throw new HttpResponseException(response()->json(['count' => $this->total()]));
        }
        // Варианты параметра — запросом, когда его открыли (`X-Filter-Pane`): модели, города и марки сразу весили бы сотни
        // килобайт.
        $pane = $this->request->headers->get('X-Filter-Pane');
        if (is_string($pane) && isset($this->facets[$pane])) {
            throw new HttpResponseException(response()->view('ui.filter-body', ['facets' => $this, 'pane' => $pane]));
        }
        // Окно «Фильтр» просит фрейм карточки — отвечаем им сразу, без страниц списка.
        if (Detail::key($this->request) === Detail::FILTER && $this->request->header('Turbo-Frame') === Detail::FRAME) {
            throw new HttpResponseException(response($this->panel()->render()));
        }

        return $q;
    }

    /** Тот же выбор на другом запросе — счётчики пилюль; $except — чип (или чипы), который не учитывать. */
    public function applyTo(Builder|Relation $q, string|array|null $except = null): Builder|Relation
    {
        $b = $q instanceof Relation ? $q->getQuery() : $q;
        foreach ($this->facets as $key => $f) {
            if (! in_array($key, (array) $except, true) && $this->narrows($key)) {
                $this->narrow($b, $key, $f);
            }
        }

        return $q;
    }

    /**
     * Чип сужает список. Лупа ищет мимо пилюль, но выбранный человеком чип держит (30.11.2026, владелец: «ставлю фильтр по
     * вендору — при вводе в поиск он сбрасывается, оч неудобно»; до того поиск шёл мимо всех чипов). Умолчания экрана
     * («Кроме Каркаде», включённый сам переключатель) поиск не сужают — их человек не выбирал.
     */
    private function narrows(string $key): bool
    {
        if (! $this->searching()) {
            return true;
        }
        $raw = $this->request->query->has($key) ? $this->request->query($key) : null;

        return is_string($raw) && $raw !== '' && ! $this->isImplied($key);
    }

    /** Колонка с исключением — `not in` (новый вендор появился — он в списке); своё условие — развёрнутым выбором. */
    private function narrow(Builder $b, string $key, Facet $f): void
    {
        $out = $this->excluded($key);
        $out !== null && $f->apply === null ? $f->exclude($b, $out) : $f->constrain($b, $this->selected($key));
    }

    /** Сколько строк при текущем выборе — начальное число на «Показать N». */
    public function total(): int
    {
        if ($this->total === null) {
            $q = Facet::bare(($this->applied ?? $this->base)?->toBase());
            $this->total = $this->countExpr === 'count(*)' ? $q->getCountForPagination() : (int) $q->selectRaw("{$this->countExpr} as n")->value('n');
        }

        return $this->total;
    }

    /**
     * Чипы для ряда: у каждого варианты на базе с прочими выбранными чипами. Невыбранный чип с одним вариантом не
     * рисуется — сужать нечего; выбранное значение с нулём остаётся, чтобы его можно было снять.
     *
     * @return Collection<int, object{facet: Facet, options: list<Option>, selected: list<string>, label: string}>
     */
    /** $all — все чипы с вариантами (шторка «Фильтр»); $only — один ключ (варианты открытого параметра). */
    public function chips(bool $all = false, ?string $only = null): Collection
    {
        if (! $all && $this->chips !== null) {
            return $this->chips;
        }
        if ($this->base === null) {
            return $all ? collect() : $this->chips = collect();
        }
        // Шапка вкладок колеса — ряд считает только переключатели вкладки; варианты остальных — по открытию «Фильтра».
        $lazy = ! $all && ($this->quick() || $this->saved !== null);

        $chips = collect($this->facets)->when($only !== null, fn ($c) => $c->only([$only]))->map(function (Facet $f, string $key) use ($lazy, $all) {
            // Переключатель внутри шторки другого чипа (`Facet::within`) — не в ряду: его рисует тот чип.
            if ($f->within !== null) {
                return null;
            }
            if ($lazy && ! $f->quick) {
                return null;
            }
            $selected = $this->selected($key);
            if ($f->range) {
                $raw = $selected[0] ?? null;
                [$from, $to] = $raw ? Facet::bounds($raw) : [null, null];

                return (object) ['facet' => $f, 'options' => [], 'selected' => $selected, 'on' => $raw !== null, 'value' => (string) $raw,
                    'label' => $raw ? (string) $f->rangeLabel($raw) : $f->title, 'from' => $from, 'to' => $to, 'inner' => null];
            }
            $inner = $this->innerOf($key);
            if ($f->toggle) {
                $n = $f->tally ? ($f->tally)() : null;
                if ($f->selfCount) {
                    $sub = clone $this->base;
                    $this->applyTo($sub, $key);
                    ($f->apply)($sub);
                    $n = $sub->count();
                }
                if ($n === 0 && ! $selected) {
                    return null;
                }

                return (object) ['facet' => $f, 'options' => [], 'selected' => $selected, 'label' => $f->title, 'count' => $n];
            }
            if ($f->dates) {
                return $this->periodChip($f, $selected);
            }
            $sub = clone $this->base;
            $this->applyTo($sub, $key);
            $counts = $f->counts($sub, $this->countExpr);
            $out = $this->excluded($key);
            // Исключённые — в шторке без галки (даже с нулём: вернуть), остальные варианты этого списка — с галкой.
            if ($out !== null) {
                $selected = array_values(array_diff(array_map('strval', array_keys($counts)), $out));
            }
            foreach ([...$selected, ...($out ?? [])] as $s) {
                $counts[$s] ??= 0;
            }

            $keys = array_map('strval', array_keys($counts));
            $named = $f->labels ? ($f->labels)(array_values(array_diff($keys, ['none']))) : [];
            $options = [];
            foreach ($counts as $k => $n) {
                $k = (string) $k;
                $o = $k === 'none' ? new Option('none', (string) $f->none) : ($named[$k] ?? ($f->labels ? null : new Option($k, $k)));
                if (! $o) {
                    continue;
                }
                $o->count = $n;
                $o->selected = in_array($k, $selected, true) || ($f->single && ! $selected && $k === $f->default);
                // Пустой вариант в шторке не нужен — разве что он выбран и его надо снять (и «Все» одиночного выбора), или
                // исключён (вернуть): без него «Кроме Carcade» там, где Carcade нет, подписывался единственным оставшимся
                // вендором — будто его выбрали (17.11.2026).
                if ($n === 0 && ! $o->selected && $k !== $f->default && ! in_array($k, $out ?? [], true)) {
                    continue;
                }
                $options[$k] = $o;
            }
            if ($f->natural) {
                $order = array_flip([...array_keys($named), 'none']);
                uksort($options, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
            } else {
                uasort($options, fn (Option $a, Option $b) => [$b->count, $a->key === 'none' ? 1 : 0, $a->label] <=> [$a->count, $b->key === 'none' ? 1 : 0, $b->label]);
            }
            // Сужать нечего — чипа нет. Но ряд не прыгает от соседних чипов: если без них вариантов больше одного,
            // чип стоит и с одним вариантом.
            if ($this->always && ! $selected && $out === null && $options === [] && ! $inner) {
                return null;
            }
            if (! $this->always && ! $inner && ! $selected && count(array_filter($options, fn (Option $o) => $o->count > 0)) < 2
                && ($f->count || ! $this->active() || count(array_filter($f->counts(clone $this->base, $this->countExpr))) < 2)) {
                return null;
            }
            $picked = array_values(array_filter($options, fn (Option $o) => $o->selected && $o->key !== $f->default));
            // Почти всё отмечено — человек исключал: «Кроме Каркаде», а не «4 вендора».
            $left = array_values(array_filter($options, fn (Option $o) => ! $o->selected));
            $outNames = collect($options)->only($out ?? [])->map(fn (Option $o) => $o->label)->values();
            $own = $f->caption && $picked ? ($f->caption)(array_map(fn (Option $o) => $o->key, $picked)) : null;
            $label = match (true) {
                $own !== null => $own,
                $out !== null && $outNames->isNotEmpty() && $outNames->count() <= 2 => 'Кроме '.$outNames->implode(', '),
                count($picked) === 1 => $picked[0]->label,
                ! $f->single && count($picked) >= 2 && $left && count($left) <= 2 && count($left) < count($picked) => 'Кроме '.implode(', ', array_map(fn (Option $o) => $o->label, $left)),
                count($picked) > 1 => count($picked).' '.Plural::of(count($picked), $f->plural),
                default => $f->title,
            };

            // Исключение помнит, кого исключили, — шторка отправляет его тем же видом (`!22`), не списком оставшихся.
            $on = $selected !== [] || $out !== null;
            // Внутренний переключатель снят («из других регионов») — чип говорит это сам: «Все регионы ×», × его возвращает.
            if ($inner && ! $inner->on && ! $on) {
                $label = $inner->offLabel;
                $on = true;
            }

            return (object) ['facet' => $f, 'options' => array_values($options), 'selected' => $selected, 'on' => $on, 'value' => $out !== null ? '!'.implode(',', $out) : implode(',', $selected), 'label' => $label, 'inner' => $inner];
        })->filter()->values();

        return $all ? $chips : $this->chips = $chips;
    }

    /**
     * Чип промежутка дат: быстрые варианты с числом строк при прочих чипах (одним запросом), выбранное — его подписью.
     * Свой промежуток — без варианта, полями «С» / «По».
     */
    private function periodChip(Facet $f, array $selected): object
    {
        $sub = clone $this->base;
        $this->applyTo($sub, $f->key);
        $sql = [];
        $bindings = [];
        // Считать тем же, что строка списка (`countBy`: у почты — дело): `count(*)` → `count(*) filter (…)`.
        $count = $this->countExpr;
        foreach (array_keys($f->periods()) as $k) {
            [$from, $to] = Facet::period($k);
            $sql[] = "{$count} filter (where ".implode(' and ', array_filter([$from ? "({$f->dates}) >= ?" : null, $to ? "({$f->dates}) < ?" : null])).") as \"{$k}\"";
            array_push($bindings, ...array_filter([$from, $to]));
        }
        $row = (array) Facet::bare($sub->toBase())->selectRaw(implode(', ', $sql), $bindings)->first();
        $raw = $selected[0] ?? null;
        $options = [];
        foreach ($f->periods() as $k => $label) {
            $o = new Option($k, $label);
            $o->count = (int) ($row[$k] ?? 0);
            $o->selected = $raw === $k;
            $options[] = $o;
        }
        [$from, $to] = $raw && ! isset($f->periods()[$raw]) ? Facet::period($raw) : [null, null];

        return (object) ['facet' => $f, 'options' => $options, 'selected' => $selected, 'on' => $raw !== null, 'value' => (string) $raw,
            'label' => $raw ? (string) Facet::periodLabel($raw) : $f->title, 'from' => $from?->format('Y-m-d'), 'to' => $to?->subDay()->format('Y-m-d'), 'inner' => null];
    }

    /**
     * Переключатель внутри шторки чипа `$key` (`Facet::within`): включён ли, подпись и адреса — включить и выключить; выбор
     * самого чипа при переключении сбрасывается (все варианты снова отмечены).
     *
     * @return ?object{facet: Facet, on: bool, offLabel: string, onUrl: string, offUrl: string}
     */
    public function innerOf(string $key): ?object
    {
        $f = collect($this->facets)->first(fn (Facet $f) => $f->within === $key);
        if (! $f) {
            return null;
        }

        return (object) ['facet' => $f, 'on' => $this->on($f->key), 'offLabel' => $f->title,
            'onUrl' => $this->url([$f->key => $f->byDefault ? null : '1', $key => '']),
            'offUrl' => $this->url([$f->key => $f->byDefault ? '0' : '', $key => ''])];
    }

    /** Адрес с заменой: '' остаётся в адресе — это «снять и забыть» для ListPrefs. */
    public function url(array $set): string
    {
        // Карточка строки (?peek=) после смены фильтра не открывается заново: открытая строка могла из списка уйти.
        $query = array_merge($this->request->query(), $set, ['page' => null, 'peek' => null, Portion::ROWS => null, ListPrefs::RESET => null]);
        $query = array_filter($query, fn ($v) => $v !== null && (is_string($v) || is_int($v)));

        return $this->action().($query ? '?'.str_replace('%2C', ',', http_build_query($query)) : '');
    }

    /**
     * «Сбросить» — чипы как по умолчанию (02.11.2026, владелец: «сбрасывать до тех, которые по умолчанию»; до того
     * «Сбросить» снимал всё, и умолчание экрана — «Кроме Каркаде» — тоже): адрес без чипов с `ListPrefs::RESET`, память
     * чипов стирает `ListPrefs::sync`. $also — что снять заодно (пилюля, поиск).
     */
    public function resetUrl(array $also = []): string
    {
        // Сортировка — тоже к умолчанию, если она в окне (страница держит окно — `Detail::here`): явным значением, иначе память
        // списка (`ListPrefs`) подставила бы прежнюю. У списка с рядом чипов сортировка своей кнопкой, «Сбросить» её не трогает.
        if ($this->sortOn() && Detail::here()) {
            $also = [$this->sortParam => $this->sort->default, ...$also];
        }
        $query = array_diff_key($this->request->query(), array_flip([...$this->keys(), 'page', 'peek', Portion::ROWS]));
        $query = array_filter([...$query, ...$also], fn ($v) => $v !== null && (is_string($v) || is_int($v)));

        return $this->action().'?'.str_replace('%2C', ',', http_build_query([...$query, ListPrefs::RESET => '1']));
    }

    /** Ссылка переключателя: включённый по умолчанию выключают `0`, включают — без параметра. */
    public function toggleUrl(Facet $f, bool $on): string
    {
        return $this->url([$f->key => $f->byDefault ? ($on ? '0' : null) : ($on ? '' : '1')]);
    }

    /** @return array<string, string> параметры адреса, которые форма шторки чипа несёт скрытыми полями */
    public function carry(string $except): array
    {
        return array_filter($this->request->query(), fn ($v, $k) => is_string($v) && $v !== '' && ! in_array($k, [$except, 'page', 'q', 'peek'], true), ARRAY_FILTER_USE_BOTH);
    }
}
