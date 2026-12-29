{{-- Тулбар списка: полоса пилюль (листается вбок), за ней круглые кнопки — сортировка и вид (меню у кнопки), лупа; справа
     действия экрана. Ниже — ряд чипов фильтра (x-ui.facets: менеджер, вендор, этап…). На телефоне пилюли идут своей
     строкой сверху, во второй кнопки, в третьей чипы. Всё состояние — в адресе, кроме поиска: лупа ставит тулбару
     data-searching, ряд кнопок и чипов уходит, на месте — поле с «Отмена» (как в iOS); список сужается по ходу
     набора по всему списку, мимо пилюль и чипов (live_search_controller), адрес не меняется.
     sort — App\Support\Sort списка (поля и текущее значение), пусто — кнопки сортировки нет;
     pills: ключ → подпись; dots: ключ → тон точки перед подписью (fresh, hot — легенда полос каталога); counts: ключ → число или сумма строкой («360 500 ₽» в «Деньгах»); alerts: ключ → true, когда число невыбранного варианта ждёт нас (оранжевым: «Требуют внимания», «Не разнесены»); ряд пилюль — переключатель `.segment-fit`, вид выбранного — общий; badges: ключ → ключ числа в counts, лаймовый бейдж после числа (у «Без продажной цены» — оценки менеджеров ждут решения);
     pillDefault=false — первая пилюля («Все») не выделяется: выбранное только у сужающего варианта;
     pillHome — пилюля экрана по умолчанию, её ключа нет в адресе (обычно первая; у почты первая «Требуют внимания», а открывается «Все»);
     facets — App\Support\Facets списка (чипы); search — подсказка в поле поиска (пусто — лупы нет),
     searchTarget — что подменять ответом (#list), searchUrl — куда спрашивать, если не сюда (чаты: открытый чат
     читать нельзя);
     слот pillsExtra — пилюли-ссылки в хвосте ряда («+ Группа», «Ссылки 2»);
     слот sub — второй ряд вкладок под пилюлями, до чипов; pillDrop — параметры этого
     ряда, которые пилюля снимает (`todo`, `what`, `sub`: у другой пилюли свои вкладки);
     слот extra — кнопки экрана в левой группе после сортировки (переключатель вида),
     слот actions — у правого края («+», «Из писем»);
     слот lead — заголовок экрана в одну строку с кнопками настройки списка (разделы «Работы», 13.11.2026, владелец: «справа от
     заголовка тупо пустое место — туда сортировку, лупу, вид»): строка `.toolbar-head` — первой, над пилюлями.
     Сортировка — окошко x-ui.sort: поле и направление (владелец 06.10.2026: «кнопка сортировки, окошко — выбор
     критерия и ascending/descending»); прежнего меню исходов словами («Сначала дешёвые») больше нет.
     pillQuery — с чем уходят ссылки пилюль (по умолчанию — весь адрес страницы);
     rows — шапка вкладок колеса «Предложений» (`x-admin.tab-head`, 17.11.2026, владелец): ряд кнопок (слева лупа, сортировка и
     вид из слота `extra`, справа «Фильтр» — `x-ui.filter-button`, окно во фрейме карточки), под ним переключатели вкладки
     (`Facet::quick`); на ПК — теми же рядами. Пилюль, действий и «Сбросить» в этом виде нет.
     window — обычный тулбар с пилюлями, но чипы — окном «Фильтр» (`x-ui.filter-button` у правого края, перед действиями; ряда чипов
     нет, только быстрые `Facet::quick`): парковка, 02.12.2026, владелец: «такие же классные фильтры, как в CRM»;
     toggles="head" — эти переключатели не рядом под вкладками, а среди кнопок строки заголовка, перед «Фильтром»; открыто окно
     «Фильтр» колонкой — в шапке их нет, они в нём (`.title-actions > .toolbar-row--toggles`; каталог сайта, 26.12.2026, владелец). --}}
@props(['fit' => null, 'rows' => false, 'tools' => true, 'window' => false, 'sort' => null, 'sortParam' => 'sort', 'pills' => [], 'dots' => [], 'pill' => '', 'pillParam' => 'view', 'pillDefault' => true, 'pillHome' => null, 'pillDrop' => [], 'counts' => [], 'badges' => [], 'bumps' => [], 'alerts' => [], 'name' => 'list', 'action' => null, 'search' => null, 'searchTarget' => '#list', 'searchUrl' => null, 'q' => null, 'facets' => null, 'searchOpen' => false, 'sortToggles' => [], 'facetsReset' => true, 'pillQuery' => null, 'chips' => false, 'toggles' => true])
@php
    $action ??= '/'.ltrim(request()->path(), '/');
    // pillQuery — параметры, которые несут ссылки пилюль, вместо адреса страницы (архив: пилюли ведут в каталог, и поиск и чипы
    // архива туда уезжать не должны).
    $query = $pillQuery ?? request()->query();
    $url = fn (array $set) => $action.'?'.str_replace('%2C', ',', http_build_query(array_filter(array_merge($query, $set), fn ($v) => $v !== null && $v !== '')));
    $sortUrl = fn (string $value) => \App\Support\Sort::url($value, $sortParam, $action);
    $q ??= is_string(request('q')) ? request('q') : '';
    // searchOpen — поле открыто всегда, без лупы и «Отмена» (колонка чатов, 06.10.2026: «нет смысла сворачивать»).
    $searching = $search && ($searchOpen || trim($q) !== '');
    // Короткий ряд пилюль — на широком экране чипы встают в его строку (`.toolbar--fit`, kit/filters.css).
    // fit — ряд всегда в одну строку (почта: на парковке лишняя пилюля «Требуют внимания», а места хватает, 22.11.2026).
    $fit = $fit ?? ($pills && mb_strlen(implode('', $pills)) <= 40);
    // Сортировка — в окне «Фильтр» (21.12.2026, владелец: Андрей путает фильтр и сортировку): где у списка есть чипы и страница
    // держит окно (`Detail::of` — фрейм карточки), чипы — окном (`window`), сортировка — его первой строкой (`Facets::sorted`, ставит
    // контроллер до `apply`; здесь — на случай, если не поставил), круглой ⇅ нет. Без окна — прежняя ⇅ (`x-ui.sort`).
    // chips — оставить ряд чипов (почта: «как Gmail», чипы вендора и непрочитанных у всех на виду).
    $window = $window || (! $chips && $facets && $facets->all() && \App\Support\Detail::here());
    $sortInWindow = $sort && $facets && $facets->all() && ($window || $rows);
    if ($sortInWindow && $facets->sort === null) {
        $facets->sorted($sort, $sortParam, $sortToggles);
    }
    $sortButton = $sort && ! $sortInWindow;
@endphp
@if ($rows)
<div {{ $attributes->merge(['class' => 'toolbar toolbar--rows']) }} @if ($search) data-controller="live-search" data-live-search-name-value="{{ $name }}" data-live-search-target-value="{{ $searchTarget }}" @if ($searchUrl) data-live-search-url-value="{{ $searchUrl }}" @endif @endif @if ($searching) data-searching @endif>
    @if ($search)
        <form class="toolbar-search" role="search" data-action="submit->live-search#stop">
            <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
            <input type="search" name="q" value="{{ $q }}" placeholder="{{ $search }}" autocomplete="off" enterkeyhint="search" aria-label="{{ $search }}"
                   data-live-search-target="input" data-action="input->live-search#input keydown->live-search#key">
            <button type="button" class="toolbar-search-x" data-live-search-target="clear" data-action="live-search#clear" aria-label="Очистить" hidden><x-ui.icon name="remove" class="size-4"/></button>
        </form>
        <button type="button" class="toolbar-cancel" data-action="live-search#cancel">Отмена</button>
    @endif
    <div class="toolbar-bar">
        {{-- Слева лупа, сортировка, вид; справа «Фильтр» (17.11.2026, владелец). --}}
        <div class="toolbar-side">
            {{-- tools=false — лупа и сортировка в строке названия (`x-admin.tab-head`, 18.12.2026), здесь только поле поиска. --}}
            @if ($search && $tools)<button type="button" class="btn btn-s btn-quiet btn-round shrink-0 toolbar-lens" data-lens-for="{{ $name }}" aria-label="Поиск"><x-ui.icon name="search" class="size-5"/></button>@endif
            @if ($sortButton && $tools)<x-ui.sort :sort="$sort" :url="$sortUrl" :name="$name" :toggles="$sortToggles"/>@endif
            {{ $extra ?? '' }}
            {{-- Быстрые чипы («Горит срок») на ПК — сразу после кнопок (18.11.2026, владелец: «на компе для них есть место»); на
                 телефоне — строкой ниже, лентой от края до края (16.12.2026). --}}
            @if ($facets && ! request()->headers->has('X-List'))
                <div class="toolbar-toggles max-md:hidden"><x-ui.facets :facets="$facets" :name="$name" part="toggles"/></div>
            @endif
        </div>
        @if (isset($end) || ($facets && $facets->all()))
            <div class="toolbar-side toolbar-side--end">{{ $end ?? '' }}@if ($facets && $facets->all())<x-ui.filter-button :facets="$facets"/>@endif</div>
        @endif
    </div>
    @if ($facets && ! request()->headers->has('X-List'))
        <div class="toolbar-under md:hidden"><x-ui.facets :facets="$facets" :name="$name" part="toggles"/></div>
    @endif
</div>
@else
<div {{ $attributes->merge(['class' => 'toolbar flex items-center gap-2 max-md:gap-y-3'.($fit ? ' toolbar--fit' : '')]) }} @if ($search) data-controller="live-search" data-live-search-name-value="{{ $name }}" data-live-search-target-value="{{ $searchTarget }}" @if ($searchUrl) data-live-search-url-value="{{ $searchUrl }}" @endif @if ($searchOpen) data-live-search-open-value="true" @endif @endif @if ($searching) data-searching @endif>
    @if ($search)
        <form class="toolbar-search" role="search" data-action="submit->live-search#stop">
            <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
            <input type="search" name="q" value="{{ $q }}" placeholder="{{ $search }}" autocomplete="off" enterkeyhint="search" aria-label="{{ $search }}"
                   data-live-search-target="input" data-action="input->live-search#input keydown->live-search#key">
            <button type="button" class="toolbar-search-x" data-live-search-target="clear" data-action="live-search#clear" aria-label="Очистить" hidden><x-ui.icon name="remove" class="size-4"/></button>
        </form>
        @unless ($searchOpen)<button type="button" class="toolbar-cancel" data-action="live-search#cancel">Отмена</button>@endunless
    @endif

    @isset($lead)
        <div class="toolbar-head">
            <div class="toolbar-lead">{{ $lead }}</div>
        @if ($sortButton || isset($extra) || ($search && ! $searchOpen))
    <div class="toolbar-tools">
        {{-- Лупа, сортировка, вид — одним порядком во всех разделах, как в шапке «Предложений» (17.11.2026, владелец: «заголовки,
             фильтры, кнопки в разных местах в разных разделах — скачет всё»). --}}
        @if ($search && ! $searchOpen)
            <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 toolbar-lens" data-action="live-search#open" aria-label="Поиск"><x-ui.icon name="search" class="size-5"/></button>
        @endif
        @if ($sortButton)
            <x-ui.sort :sort="$sort" :url="$sortUrl" :name="$name" :toggles="$sortToggles"/>
        @endif
        {{ $extra ?? '' }}
    </div>
        @endif
        </div>
    @endisset

    @if ($pills)
        <div class="segment-row toolbar-pills" data-title-anchor>
            <div class="segment segment-fit">
                @foreach ($pills as $key => $label)
                    <a href="{{ $url([$pillParam => $key === '' || $key === ($pillHome ?? array_key_first($pills)) ? null : $key, 'page' => null, 'rows' => null, ...array_fill_keys($pillDrop, null)]) }}" @if (! empty($alerts[$key]) && (string) $pill !== (string) $key) data-alert @endif @isset($dots[$key]) data-tone="{{ $dots[$key] }}" @endisset data-turbo-action="replace" @isset($bumps[$key]) data-pill-bump="{{ $key }}:{{ $counts[$bumps[$key]] ?? 0 }}" @endisset @if ((string) $pill === (string) $key && ($pillDefault || $key !== array_key_first($pills))) aria-current="true" @endif>
                        @isset($dots[$key])@if ($dots[$key] === 'urgent')<x-ui.icon name="urgent" fill class="mr-1 size-4 {{ (string) $pill === (string) $key ? '' : 'text-fire' }}"/>@else<span class="card-tone card-tone--{{ $dots[$key] }}"></span>@endif @endisset{{ $label }}@if (array_key_exists($key, $counts)) <span class="nums" data-pill-count="{{ $key }}">{{ $counts[$key] ?: '' }}</span>@endif
                        @isset($badges[$key])<span class="badge nums" data-pill-count="{{ $badges[$key] }}">{{ ($counts[$badges[$key]] ?? 0) ?: '' }}</span>@endisset
                    </a>
                @endforeach
                {{ $pillsExtra ?? '' }}
            </div>
        </div>
    @endif
    @isset($sub)
        {{-- Второй ряд вкладок: на ПК своей строкой между рядом пилюль с кнопками и чипами, на телефоне — сразу под пилюлями. --}}
        <div class="toolbar-sub">{{ $sub }}</div>
    @endisset
    {{-- Без пилюль кнопки слева, действия справа (`ml-auto`), на ПК чипы встают в ту же строку после кнопок. Распорки
         нет: её `md:block` из слоя утилит перебивал правило «спрятать без пилюль», и кнопки с чипами уезжали на середину. --}}

    {{-- Кнопки настройки списка — группой: на телефоне переносятся целиком, а не по одной (сортировка у пилюль, вид и
         лупа рядом ниже); на ПК обёртки нет (`contents`). --}}
    {{-- Шапка экрана — вариант «Б» (18.12.2026, владелец: «месиво с кнопками, то сверху, то снизу, то справа, то слева», выбрал
         по макету `notes/mockups/screen-head-2026-12-18.html`): лупа, сортировка с видом и действия экрана («+») — в строке заголовка
         справа, всегда в этом порядке; под заголовком только пилюли и чипы. Кнопки помечены `<!--xcar-head-->`: `x-ui.shell` вырезает
         их из своего содержимого и ставит в ряд h1; нет шелла с заголовком — остаются здесь, как раньше. Лупа там вне тулбара —
         `data-lens-for`, поле открывает `live_search_controller` по нажатию на документе. --}}
    @if (! isset($lead) && ($sortButton || isset($extra) || ($search && ! $searchOpen)))
    {!! '<!--xcar-head-->' !!}<div class="toolbar-tools">
        @if ($search && ! $searchOpen)
            <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 toolbar-lens" data-lens-for="{{ $name }}" aria-label="Поиск"><x-ui.icon name="search" class="size-5"/></button>
        @endif
        @if ($sortButton)
            <x-ui.sort :sort="$sort" :url="$sortUrl" :name="$name" :toggles="$sortToggles"/>
        @endif
        {{ $extra ?? '' }}
    </div>{!! '<!--/xcar-head-->' !!}
    @endif

    @php
        $filterBtn = $window && $facets && $facets->all();
        $headToggles = $window && $toggles === 'head';
    @endphp
    @if ($headToggles && ! request()->headers->has('X-List'))
        {!! '<!--xcar-head-->' !!}<x-ui.facets :facets="$facets" :name="$name" part="toggles"/>{!! '<!--/xcar-head-->' !!}
    @endif
    @if (isset($actions) || $filterBtn)
        {{-- Действия экрана («+», «Из писем») — последними справа, после лупы и сортировки. --}}
        {!! '<!--xcar-head-->' !!}<div class="toolbar-actions ml-auto flex shrink-0 items-center gap-2">@if ($filterBtn)<x-ui.filter-button :facets="$facets"/>@endif{{ $actions ?? '' }}</div>{!! '<!--/xcar-head-->' !!}
    @endif

    {{-- Пока идёт живой поиск, сервер отдаёт страницу ради списка — чипы ему не нужны. --}}
    @if ($facets && ! $headToggles && ! request()->headers->has('X-List'))
        @if ($window)
            <x-ui.facets :facets="$facets" :name="$name" part="toggles"/>
        @else
            <x-ui.facets :facets="$facets" :name="$name" :reset="$facetsReset"/>
        @endif
    @endif
</div>
@endif
