{{-- Окно «Фильтр» вкладок колеса «Предложений» (`?peek=filter`, `Detail::FILTER`, 17.11.2026, владелец: «фильтр видом окошка, как
     предложение: на компе всё сдвигается, на телефоне снизу») — тот же фрейм `x-ui.detail`, что карточка строки: полоса с ручкой
     и «Закрыть», тело листается, подвал «Сбросить» / «Показать N» всегда на экране. Рисует `Facets::panel` (фрейм — сразу из
     `Facets::apply`, страница — шелл через `Detail::html`); `pane` — варианты одного параметра, грузятся по нажатию строки
     (`X-Filter-Pane`). Сверху «Сохранённые фильтры» — строка со «›», экран с названиями и что с ними сделать. Ниже параметры строками, как «Настройки» iOS:
     чип со списком — «Менеджер — Иван Петров ›», варианты — экраном того же окна («‹ Менеджер» — назад); числа «от–до» —
     полями в строке; переключатели — свитчами. Логику держит `filter_controller` тем же правилом, что шторка чипа: отмечено
     всё — без фильтра, снятых меньше — «кроме»; в адрес — только тронутое и стоявшее в адресе. --}}
@php
    $pane ??= null;
    $sort = $facets->sort;
    $chips = $facets->chips(true, $pane);
    $state = $facets->state();
    $carry = collect(request()->query())->except([...$facets->keys(), 'page', 'q', 'peek', 'part', 'rows', 'reset', ...($facets->sort ? [$facets->sortParam()] : [])])->filter(fn ($v) => is_string($v) && $v !== '')->all();
    $panes = $chips->reject(fn ($c) => $c->facet->toggle || $c->facet->range);
    if ($pane === null) {
        $saved = $facets->savedFilters();
        $here = $facets->savedHere();
        // Куда сохранять — адрес списка (`SavedFilter::PATHS`): «Предложения» — /offers/filters, «Наличие» парковки — /cars/filters.
        $filtersUrl = (\App\Support\Facets\SavedFilter::PATHS[$facets->saved] ?? '/offers').'/filters';
        // Подсказка названия — что выбрано сейчас: «Иван Петров, горит срок». Умолчание экрана «Кроме Каркаде» — не выбор.
        $hint = $chips->filter(fn ($c) => ($c->on ?? $c->selected !== []) && ! $c->facet->byDefault && ! $facets->isImplied($c->facet->key))
            ->map(fn ($c) => $c->facet->toggle ? mb_strtolower($c->facet->title) : ($c->facet->range || $c->facet->dates ? $c->facet->title.' '.mb_strtolower($c->label) : $c->label))
            ->take(3)->implode(', ');
        $hint = $hint !== '' ? mb_strtoupper(mb_substr($hint, 0, 1)).mb_substr($hint, 1) : (match ($facets->saved) {
            // Без выбранного — название вкладки своего экрана: у «Наличия» парковки свои пилюли, по умолчанию «На парковке».
            'park-cars' => \App\Http\Park\VehicleController::PRESETS[request()->query('preset', 'stored')] ?? null,
            default => \App\Http\Admin\OfferController::PRESETS[request()->query('preset')] ?? null,
        } ?? 'Мой фильтр');
    }
@endphp
@if ($pane === null)
<x-ui.detail data-controller="filter" :data-filter-url-value="$facets->url([])" aria-label="Фильтр">
<div class="detail-bar" data-action="pointerdown->detail#grab">
    <span class="detail-handle" aria-hidden="true"></span>
    <span class="detail-bar-title mr-auto">Фильтр</span>
    <a class="bar-btn bar-solo" href="{{ \App\Support\Detail::close() }}" data-turbo-frame="detail" data-turbo-prefetch="false" data-detail-target="close" data-action="detail#close:prevent" aria-label="Закрыть"><x-ui.icon name="close"/></a>
</div>
<div class="detail-body">
{{-- Сортировка — строкой окна, как параметры фильтра (21.12.2026, владелец: Андрей путает фильтр и сортировку; меню «Сортировать по»
     первой карточкой вышло «месивом» — выбран вариант В по снимкам): «Сортировка — Дата приёма, сначала старые ›», нажатие — экран
     того же окна (`data-pane="sort"`, рисуется сразу; направление словами в строке — только не своё у поля, иначе длинное
     «Последнее подтверждение, сначала новые» не влезало в окно ПК): сверху направление словами поля (`Sort::words`), ниже поля с кружком. Выбор
     уходит вместе с фильтром по «Показать N» — скрытым полем формы (`filter#sorting`). Ниже в той же группе — переключатели вида,
     что стояли у сортировки («По парковкам»), они переходят сразу. Сортировку ставит контроллер (`Facets::sorted`). --}}
@if ($sort)
    @php
        $soft = fn (string $w) => preg_match('/^\p{Lu}\p{Ll}/u', $w) ? mb_lcfirst($w) : $w;
        [$downWord, $upWord] = $sort->words();
    @endphp
    <div class="filter-main list mb-4" data-filter-target="main">
        <button type="button" class="row w-full text-left" data-action="filter#push" data-filter-pane-param="sort">
            <x-ui.icon name="sort" class="filter-ico size-[18px]"/>
            <span class="shrink-0">Сортировка</span>
            <span class="filter-value min-w-0 flex-1 truncate text-right" data-filter-sort-label>{{ $sort->label() }}@if ($sort->dir() !== $sort->options[$sort->key][1]), {{ $soft($sort->desc ? $downWord : $upWord) }}@endif</span>
            <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
        </button>
        @foreach ($facets->sortToggles() as $toggle)
            @php [$label, $href, $on] = $toggle; @endphp
            <a href="{{ $href }}" class="row" data-turbo-prefetch="false" data-action="filter#go">
                @isset($toggle[3])<x-ui.icon :name="$toggle[3]" class="filter-ico size-[18px]"/>@endisset
                <span class="min-w-0 flex-1">{{ $label }}</span>
                <input type="checkbox" class="switch pointer-events-none shrink-0" tabindex="-1" aria-hidden="true" @checked($on)>
            </a>
        @endforeach
    </div>
@endif
{{-- «Сохранённые фильтры» — строкой со «›», как параметры (17.11.2026, владелец: «только названия — слишком много места»;
     выпадающее меню — «категорически не подходит»): нажатие — экран того же окна (`filter#push`, панель `saved`): названия
     одной строкой, у открытого галка; ниже «Сохранить текущий…» и для открытого — «Переименовать…», «Обновить выбранным»,
     «Удалить». Панель — вне GET-формы фильтра (в ней свои формы). Формы — всей страницей (`_top`): формы окна иначе отвечают
     в само окно (`DetailBack`); `filter#send` снимает запись окна «Назад» и помечает окно на перерисовку. --}}
@if ($facets->saved)
    <div class="filter-pane" data-filter-target="pane" data-pane="saved" data-static hidden>
        <div class="filter-pane-head"><button type="button" class="filter-back" data-action="filter#pop"><x-ui.icon name="back" class="size-5"/>Сохранённые фильтры</button></div>
        @if ($saved->isNotEmpty())
            <div class="list mb-4">
                @foreach ($saved as $sf)
                    <a href="{{ $sf->url() }}" class="row" data-turbo-prefetch="false" data-action="filter#go">
                        <span class="min-w-0 flex-1 truncate">{{ $sf->name }}</span>
                        @if ($here?->is($sf))<x-ui.icon name="selected" class="size-5 shrink-0 text-accent"/>@endif
                    </a>
                @endforeach
            </div>
        @else
            <p class="mb-4 px-1 text-sm text-ink-muted">Сохранённых пока нет</p>
        @endif
        <div class="list mb-4">
            <button type="button" class="row w-full text-left text-accent-text" data-action="filter#reveal" data-filter-edit-param="new"><x-ui.icon name="add" class="filter-ico size-[18px] !text-current"/><span class="min-w-0 flex-1">Сохранить текущий…</span></button>
            @if ($here)
                <button type="button" class="row w-full text-left" data-action="filter#reveal" data-filter-edit-param="rename"><x-ui.icon name="edit" class="filter-ico size-[18px]"/><span class="min-w-0 flex-1">Переименовать «{{ $here->name }}»…</span></button>
                <button type="submit" form="filter-update" class="row w-full text-left"><x-ui.icon name="retry" class="filter-ico size-[18px]"/><span class="min-w-0 flex-1">Обновить выбранным</span></button>
                <button type="submit" form="filter-delete" class="row w-full text-left text-danger"><x-ui.icon name="delete" class="filter-ico size-[18px] !text-current"/><span class="min-w-0 flex-1">Удалить</span></button>
            @endif
        </div>
        <div class="filter-edit" data-edit="new" hidden>
            <form method="post" action="{{ $filtersUrl }}" class="flex items-center gap-2" data-turbo-frame="_top" data-action="submit->filter#send">
                @csrf
                <input type="hidden" name="list" value="{{ $facets->saved }}">
                <input type="hidden" name="query" value="">
                <input type="text" name="name" value="{{ $hint }}" maxlength="60" class="field-input field-s min-w-0 flex-1" aria-label="Название фильтра" required>
                <button type="submit" class="btn btn-s btn-accent shrink-0">Сохранить</button>
            </form>
        </div>
        @if ($here)
            <div class="filter-edit" data-edit="rename" hidden>
                <form method="post" action="{{ $filtersUrl }}/{{ $here->id }}" class="flex items-center gap-2" data-turbo-frame="_top" data-action="submit->filter#send">
                    @csrf
                    @method('patch')
                    <input type="text" name="name" value="{{ $here->name }}" maxlength="60" class="field-input field-s min-w-0 flex-1" aria-label="Название" required>
                    <button type="submit" class="btn btn-s btn-accent shrink-0">Переименовать</button>
                </form>
            </div>
            <form id="filter-update" method="post" action="{{ $filtersUrl }}/{{ $here->id }}" hidden data-turbo-frame="_top" data-action="submit->filter#send">
                @csrf
                @method('patch')
                <input type="hidden" name="query" value="">
            </form>
            <form id="filter-delete" method="post" action="{{ $filtersUrl }}/{{ $here->id }}" hidden data-turbo-frame="_top" data-action="submit->filter#send" data-confirm="Удалить фильтр «{{ $here->name }}»?" data-confirm-label="Удалить">
                @csrf
                @method('delete')
            </form>
        @endif
    </div>
@endif
<form method="get" action="{{ $facets->action() }}" id="filter-form" class="filter-form" data-filter-target="form" data-action="change->filter#change input->filter#input submit->filter#submit">
    @foreach ($carry as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    {{-- Значения чипов со списком — вне `.list`: между строками они рвали волосяные линии. --}}
    @foreach ($panes as $chip)<input type="hidden" name="{{ $chip->facet->key }}" value="{{ $chip->value }}" data-orig="{{ $state[$chip->facet->key] ?? '' }}" data-filter-value="{{ $chip->facet->key }}">@endforeach
    <div class="filter-pane" data-filter-target="pane" data-pane="">
        <div class="list">
            {{-- «Сохранённые фильтры» — первой строкой параметров (21.12.2026: отдельной группой висели островком). --}}
            @if ($facets->saved)
                <button type="button" class="row w-full text-left" data-action="filter#push" data-filter-pane-param="saved">
                    <x-ui.icon name="favorite" class="filter-ico size-[18px]"/>
                    <span class="shrink-0">Сохранённые фильтры</span>
                    <span class="filter-value min-w-0 flex-1 truncate text-right">{{ $here?->name }}</span>
                    <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                </button>
            @endif
            @foreach ($chips as $chip)
                @php $f = $chip->facet; $key = $f->key; $orig = $state[$key] ?? ''; @endphp
                @if ($f->toggle)
                    <label class="row row-switch">
                        <input type="hidden" name="{{ $key }}" value="" data-orig="{{ $orig }}">
                        @if ($f->icon)<x-ui.icon :name="$f->icon" class="filter-ico size-[18px]"/>@endif
                        <span class="min-w-0 flex-1">{{ $f->title }}</span>
                        @if ($chip->count)<span class="nums text-sm text-ink-muted">{{ $chip->count }}</span>@endif
                        <input type="checkbox" class="switch shrink-0" name="{{ $key }}" value="1" @checked($chip->selected) data-orig="{{ $orig }}">
                    </label>
                @elseif ($f->range)
                    <div class="row filter-range">
                        @if ($f->icon)<x-ui.icon :name="$f->icon" class="filter-ico size-[18px]"/>@endif
                        <span class="mr-auto">{{ $f->title }}</span>
                        <input type="hidden" name="{{ $key }}" value="{{ $chip->value }}" data-orig="{{ $orig }}" data-filter-range="{{ $key }}">
                        <input type="text" inputmode="numeric" class="field-input field-s filter-num" placeholder="от" value="{{ $chip->from !== null ? ($f->money || $f->unit === 'км' ? \App\Support\Money::nums($chip->from) : $chip->from) : '' }}" form="filter-none" data-filter-edge="{{ $key }}" @if ($f->money || $f->unit === 'км') data-money @endif aria-label="{{ $f->title }} от" autocomplete="off">
                        <span class="text-ink-muted">–</span>
                        <input type="text" inputmode="numeric" class="field-input field-s filter-num" placeholder="до" value="{{ $chip->to !== null ? ($f->money || $f->unit === 'км' ? \App\Support\Money::nums($chip->to) : $chip->to) : '' }}" form="filter-none" data-filter-edge="{{ $key }}" @if ($f->money || $f->unit === 'км') data-money @endif aria-label="{{ $f->title }} до" autocomplete="off">
                    </div>
                @else
                    <button type="button" class="row w-full text-left" data-action="filter#push" data-filter-pane-param="{{ $key }}">
                        @if ($f->icon)<x-ui.icon :name="$f->icon" class="filter-ico size-[18px]"/>@endif
                        <span class="shrink-0">{{ $f->title }}</span>
                        <span class="filter-value min-w-0 flex-1 truncate text-right" data-filter-label="{{ $key }}" @if ($f->any) data-empty="{{ $f->any }}" @endif>{{ $chip->on ? $chip->label : ($f->any ?? 'Все') }}</span>
                        <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                    </button>
                @endif
            @endforeach
        </div>
    </div>
    @if ($sort)
        @php $sortDesc = $sort->desc; @endphp
        <div class="filter-pane" data-filter-target="pane" data-pane="sort" data-static hidden>
            <div class="filter-pane-head"><button type="button" class="filter-back" data-action="filter#pop"><x-ui.icon name="back" class="size-5"/>Сортировка</button></div>
            <input type="hidden" name="{{ $facets->sortParam() }}" value="{{ $sort->value() }}" data-orig="{{ $sort->value() }}" data-filter-sort>
            <x-ui.segment class="mb-4" name="filter-sort-dir" :value="$sortDesc ? 'desc' : 'asc'" :options="[
                'desc' => ['label' => $downWord, 'attrs' => ['form' => 'filter-none', 'data-filter-sort-dir' => '']],
                'asc' => ['label' => $upWord, 'attrs' => ['form' => 'filter-none', 'data-filter-sort-dir' => '']],
            ]"/>
            <div class="list mb-3">
                @foreach ($sort->options as $key => $opt)
                    <label class="row row-check">
                        <span class="min-w-0 flex-1 truncate">{{ $opt[0] }}</span>
                        <span class="check"><input type="radio" name="filter-sort-key" value="{{ $key }}" form="filter-none" @checked($key === $sort->key)
                            data-filter-sort-key data-dir="{{ $opt[1] }}" data-label="{{ $opt[0] }}" data-words="{{ json_encode($sort->words($key), JSON_UNESCAPED_UNICODE) }}"></span>
                    </label>
                @endforeach
            </div>
        </div>
    @endif
    {{-- Варианты параметров — по открытию (`filter#push`, `X-Filter-Pane`). --}}
    <div data-filter-target="panes"></div>
</form>
</div>
<div class="detail-foot">
    <div class="detail-action filter-foot">
        <a href="{{ $facets->resetUrl() }}" class="btn btn-quiet shrink-0" data-turbo-prefetch="false" data-action="filter#go">Сбросить</a>
        <button type="submit" form="filter-form" class="btn btn-accent min-w-0 flex-1" data-filter-target="submit">Показать <span class="nums">{{ $facets->total() }}</span></button>
    </div>
</div>
</x-ui.detail>
@else
    @foreach ($panes as $chip)
        @php
            $f = $chip->facet;
            $key = $f->key;
            $on = $chip->on ?? $chip->selected !== [];
            $groups = $f->groups ?: ['' => array_map(fn ($o) => $o->key, $chip->options)];
            $byKey = collect($chip->options)->keyBy('key');
        @endphp
        <div class="filter-pane" data-filter-target="pane" data-pane="{{ $key }}">
            {{-- «‹ Вендор» и «Исключить все» — одной строкой (01.12.2026, владелец: экран параметра «очень странно выглядит» — между
                 заголовком, кнопкой и списком зияли пустоты). --}}
            @php $many = ! $f->dates && ! $f->single && count($chip->options) > 1; @endphp
            <div class="filter-pane-head">
                <button type="button" class="filter-back" data-action="filter#pop"><x-ui.icon name="back" class="size-5"/>{{ $f->title }}</button>
                @if ($many)<button type="button" class="facet-all" data-action="filter#all" data-filter-key-param="{{ $key }}">{{ $on ? 'Выбрать все' : 'Исключить все' }}</button>@endif
            </div>
            @if ($f->dates)
                <div class="list mb-3">
                    @foreach ($chip->options as $o)
                        <label class="row row-check">
                            <span class="min-w-0 flex-1 truncate">{{ $o->label }}</span>
                            <span class="nums text-sm text-ink-muted">{{ $o->count }}</span>
                            <span class="check"><input type="radio" name="{{ $key }}-quick" value="{{ $o->key }}" form="filter-none" @checked($o->selected) data-filter-quick="{{ $key }}" data-label="{{ $o->label }}"></span>
                        </label>
                    @endforeach
                </div>
                <div class="facet-days">
                    <div class="facet-day"><span class="text-sm text-ink-muted">С</span><x-ui.date :name="'filter-'.$key.'-from'" :value="$chip->from" placeholder="Дата" form="filter-none" data-filter-day="{{ $key }}"/></div>
                    <div class="facet-day"><span class="text-sm text-ink-muted">По</span><x-ui.date :name="'filter-'.$key.'-to'" :value="$chip->to" placeholder="Дата" form="filter-none" data-filter-day="{{ $key }}"/></div>
                </div>
                <button type="button" class="facet-all" data-action="filter#clear" data-filter-key-param="{{ $key }}">{{ $f->any ?? 'Любой' }}</button>
            @else
                @if ($many && count($chip->options) > 8)
                    <div class="facet-tools">
                        <input type="search" class="field-input field-s min-w-0 flex-1" placeholder="Найти" autocomplete="off" enterkeyhint="search" form="filter-none" data-action="input->filter#find keydown.enter->filter#stop">
                    </div>
                @endif
                @foreach ($groups as $label => $keys)
                    @php $rows = collect($keys)->map(fn ($k) => $byKey->get((string) $k))->filter(); @endphp
                    @continue($rows->isEmpty())
                    @if ($label !== '')<div class="list-cap pt-2">{{ $label }}</div>@endif
                    <div class="list mb-3">
                        @foreach ($rows as $o)
                            <label class="row row-check" data-filter-item data-name="{{ mb_strtolower($o->label.' '.$o->hint) }}">
                                @if ($o->vendor)<x-vendor.logo :vendor="$o->vendor" class="facet-mark size-7 shrink-0"/>
                                @elseif ($o->user)<x-ui.avatar :user="$o->user" :size="28" class="facet-mark"/>
                                @elseif ($o->category)<x-ui.cat-icon :category="$o->category" class="facet-mark !m-0 size-6 shrink-0"/>
                                @endif
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate">{{ $o->label }}</span>
                                    @if ($o->hint)<span class="row-sub text-sm text-ink-muted">{{ $o->hint }}</span>@endif
                                </span>
                                <span class="nums text-sm text-ink-muted">{{ $o->count }}</span>
                                <span class="check">
                                    @if ($f->single)
                                        <input type="radio" name="{{ $key }}-one" form="filter-none" value="{{ $o->key === $f->default ? '' : $o->key }}" @checked($o->selected) data-filter-box="{{ $key }}" data-label="{{ $o->label }}">
                                    @else
                                        <input type="checkbox" form="filter-none" value="{{ $o->key }}" @checked($o->selected || ! $on) data-filter-box="{{ $key }}" data-label="{{ $o->label }}">
                                    @endif
                                </span>
                            </label>
                        @endforeach
                    </div>
                @endforeach
            @endif
        </div>
    @endforeach
@endif
