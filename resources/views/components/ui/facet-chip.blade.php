{{-- Чип фильтра со шторкой. Не выбран — «Менеджер ▾»; выбран — само значение лаймом («Иван Петров», «2 менеджера»)
     и × рядом: кнопка в кнопке не бывает, поэтому чип — две части в одной капсуле. В шторке — галки по вариантам
     списка с числом справа, поиск сверху, когда вариантов больше 8, и «Показать N»: число переспрашивает
     facets_controller тем же адресом с X-Count. Один выбор (single) — радио, применяется сразу. На ПК с мышью шторка
     открывается поповером у чипа (x-ui.sheet anchor), на телефоне — снизу. --}}
@props(['chip', 'facets', 'id'])
@php
    $f = $chip->facet;
    $key = $f->key;
    // Умолчание экрана (`Facets::implied`: «Взятые в работу» в «Оплатах», «Кроме Каркаде») — не выбор: серым названием фильтра,
    // без лайма и × (22.11.2026, владелец: «фильтр по умолчанию — не то, что нужно высвечивать, так и должно быть»).
    $implied = $facets->isImplied($f->key);
    // Галки в окне — по настоящему выбору, умолчание тоже: исключённое им («Не взял в работу») — без галки (владелец).
    $picked = $chip->on ?? $chip->selected !== [];
    $on = ! $implied && $picked;
    $groups = $f->groups ?: ['' => array_map(fn ($o) => $o->key, $chip->options)];
    $byKey = collect($chip->options)->keyBy('key');
@endphp
<div class="contents" data-controller="sheet">
    @if ($on && ! $f->single)
        <span class="pill facet-on" aria-current="true">
            <button type="button" class="facet-open" data-action="sheet#open" aria-controls="{{ $id }}">{{ $chip->label }}</button>
            <a href="{{ ($chip->inner ?? null) && ! $chip->inner->on && ! $chip->selected ? $chip->inner->onUrl : $facets->url([$key => '']) }}" class="facet-x" data-turbo-action="replace" data-turbo-prefetch="false" aria-label="Снять «{{ $f->title }}»"><x-ui.icon name="x" class="size-3.5"/></a>
        </span>
    @else
        <button type="button" class="pill !pr-2.5" data-action="sheet#open" aria-controls="{{ $id }}" @if ($on) aria-current="true" @endif>{{ $implied ? $f->title : $chip->label }}<x-ui.icon name="chevron-down" class="size-4"/></button>
    @endif
    <x-ui.sheet :id="$id" :title="$f->title" anchor :class="! $f->single && count($chip->options) > 8 ? 'sheet-steady-phone' : ''">
        @if ($f->dates)
            {{-- Промежуток дат (`Facet::dates`): быстрые варианты строками-радио, свои края — «С» и «По» календарём. Поля дат
                 вне формы (`form` без формы): в адрес уходит одно значение — `7d` или `2026-10-01~2026-10-15`. --}}
            <form method="get" action="{{ $facets->action() }}" data-turbo-action="replace" data-turbo-prefetch="false" data-controller="facets" data-action="change->facets#tick">
                @foreach ($facets->carry($key) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                <input type="hidden" name="{{ $key }}" value="{{ $chip->value }}" data-facets-target="value">
                <div class="list mb-3">
                    @foreach ($chip->options as $o)
                        <label class="row row-check">
                            <span class="min-w-0 flex-1 truncate">{{ $o->label }}</span>
                            <span class="nums text-sm text-ink-muted">{{ $o->count }}</span>
                            <span class="check"><input type="radio" name="{{ $id }}-quick" value="{{ $o->key }}" form="{{ $id }}-none" @checked($o->selected) data-facets-target="quick"></span>
                        </label>
                    @endforeach
                </div>
                <div class="facet-days">
                    <div class="facet-day"><span class="text-sm text-ink-muted">С</span><x-ui.date :name="$id.'-from'" :value="$chip->from" placeholder="Дата" form="{{ $id }}-none" data-facets-target="day"/></div>
                    <div class="facet-day"><span class="text-sm text-ink-muted">По</span><x-ui.date :name="$id.'-to'" :value="$chip->to" placeholder="Дата" form="{{ $id }}-none" data-facets-target="day"/></div>
                </div>
                <div class="facet-submit">
                    <button type="submit" class="btn btn-accent w-full" data-facets-target="submit">Показать <span class="nums">{{ $facets->total() }}</span></button>
                </div>
            </form>
        @else
        {{-- Переключатель шторки (`Facet::within`, 22.10.2026): «Показывать из других регионов» в «Городе» — по умолчанию
             выключен, видны города своих регионов; включили — все города, все отмечены. Своя GET-форма вне формы чипа. --}}
        @if ($inner = $chip->inner ?? null)
            <form method="get" action="{{ $facets->action() }}" data-turbo-action="replace" data-turbo-prefetch="false" class="list mb-3" data-controller="autosubmit">
                @foreach ($facets->carry($key) as $k => $v)@continue($k === $inner->facet->key)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                <input type="hidden" name="{{ $inner->facet->key }}" value="{{ $inner->on ? '0' : '' }}">
                <label class="row row-switch">
                    <span class="min-w-0 flex-1">Показывать из других регионов</span>
                    <input type="checkbox" class="switch" @checked(! $inner->on) data-action="change->autosubmit#submit">
                </label>
            </form>
        @endif
        <form method="get" action="{{ $facets->action() }}" data-turbo-action="replace" data-turbo-prefetch="false" data-controller="facets" data-action="change->facets#tick" @if ($f->single) data-facets-single-value="true" @endif>
            @foreach ($facets->carry($key) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            @unless ($f->single)<input type="hidden" name="{{ $key }}" value="{{ $chip->value ?? implode(',', $chip->selected) }}" data-facets-target="value">@endunless
            {{-- Фильтр не включён — отмечено всё: показано всё, снимают лишнее. Справа кнопка «Выбрать все» / «Исключить все». --}}
            @if (! $f->single && count($chip->options) > 1)
                <div class="facet-tools">
                    @if (count($chip->options) > 8)
                        <input type="search" class="field-input field-s min-w-0 flex-1" placeholder="Найти" autocomplete="off" enterkeyhint="search" data-action="input->facets#filter keydown.enter->facets#stop">
                    @endif
                    <button type="button" class="facet-all" data-facets-target="all" data-action="facets#all">{{ $picked ? 'Выбрать все' : 'Исключить все' }}</button>
                </div>
            @endif
            @foreach ($groups as $label => $keys)
                @php $rows = collect($keys)->map(fn ($k) => $byKey->get((string) $k))->filter(); @endphp
                @continue($rows->isEmpty())
                @if ($label !== '')<div class="list-cap pt-2">{{ $label }}</div>@endif
                <div class="list mb-3">
                    @foreach ($rows as $o)
                        <label class="row row-check" data-facets-target="item" data-name="{{ mb_strtolower($o->label.' '.$o->hint) }}">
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
                                    <input type="radio" name="{{ $key }}" value="{{ $o->key === $f->default ? '' : $o->key }}" @checked($o->selected) data-facets-target="box">
                                @else
                                    <input type="checkbox" value="{{ $o->key }}" @checked($o->selected || ! $picked) data-facets-target="box">
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>
            @endforeach
            @unless ($f->single)
                <div class="facet-submit">
                    <button type="submit" class="btn btn-accent w-full" data-facets-target="submit">Показать <span class="nums">{{ $facets->total() }}</span></button>
                </div>
            @endunless
        </form>
        @endif
    </x-ui.sheet>
</div>
