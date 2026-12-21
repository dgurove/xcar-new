{{-- Шапка вкладок колеса «Предложений» — одна на пять видов: предложения, сделки, гараж, галерея, закупки (17.11.2026, владелец:
     «во всех вкладках шапки привести к единому модулю»). Ряды:
     1 — название-колесо (`x-ui.tab-title`: ˄ ˅ к соседней вкладке, на ПК колесо — тремя столбцами) и действия экрана (слот
         `actions`: «Из писем», «+ Новый», выгрузка);
     2 — только кнопки: слева лупа, сортировка, вид, справа «Фильтр» (`x-ui.toolbar rows`), все высотой 36 px; под ними слева «Выбрать» и быстрые чипы одной строкой;
     3 — переключатели вкладки (`Facet::quick`: «Горит срок», «Переоценка»); остальное и что выбрано — в окне «Фильтр».
     Пустой ряд не рисуется; на ПК — те же ряды. Ссылки колеса несут только вид (`keep`): чипы каждая вкладка берёт из своей памяти. --}}
@props(['presets', 'preset', 'counts' => [], 'sections' => [], 'sort' => null, 'name' => 'list', 'facets' => null, 'search' => null, 'views' => null, 'view' => false, 'fallback' => 'Предложения', 'select' => false])
{{-- «Не распределено» сделок (наш шаг, что не подошёл ни под одну вкладку «Сделать») — только когда там что-то есть. --}}
@php($presets = ($counts['todo'] ?? 0) || $preset === 'todo' ? $presets : array_diff_key($presets, ['todo' => true]))
{{-- Ссылки колеса несут и `mine_as` (24.11.2026): главный администратор смотрит «Только мои» сотрудника, и переход по вкладке
     выбор не теряет. --}}
{{-- У «Все сделки» в колесе красного счётчика нет (24.11.2026, владелец): дела видны по вкладкам сделки. Красное — только своё
     (26.11.2026, `Responsibility::wheel`): у главного администратора — всё, у сотрудника — по «Ответственным». --}}
@php($mine = \App\Http\Admin\OfferController::tabMine(auth()->user()))
@php([$counts, $badges] = auth()->user() ? \App\Offers\Responsibility::wheel(auth()->user(), $counts, $mine['as'] ?? null) : [$counts, []])
<div class="title-row">
    <x-ui.tab-title :pills="$presets" :pill="$preset" pill-param="preset" pill-home="" :counts="$counts" :badges="$badges" :bumps="['legacy' => 'legacy_drafts']" :sections="$sections" :heads="['all', ...array_keys(\App\Http\Admin\OfferController::SUMMARIES)]" :waits="array_values(array_diff([...\App\Offers\DealTabs::WAITING, 'pickup_moving'], array_keys($badges)))" :dots="[...array_keys(\App\Offers\DealTabs::TABS), ...array_keys(\App\Http\Admin\PickupController::TABS)]" :columns="\App\Http\Admin\OfferController::wheelColumns(auth()->user())" :skip-empty="! $facets?->active()" :keep="[\App\Support\ListView::PARAM, 'mine_as']" :mine="$mine" :fallback="$fallback" id="offers-tabs"/>
    {{-- Строка названия — лупа, сортировка, «+» (слот `add`), как на всех экранах-списках; вид, «Выбрать» и прочие действия
         страницы (`actions`: выгрузка, «Из писем», «Оценить») — вторым рядом кружков, «Фильтр» справа в нём (18.12.2026, владелец
         выбрал «Б» без «⋯» по макету `notes/mockups/wheel-head-2026-12-18.html`). Лупа здесь вне тулбара — `data-lens-for`. --}}
    {{-- Второго ряда ради одних действий страницы нет (18.12.2026, «Закупки»: один глаз в целом ряду — «криво»): нет ни вида, ни
         «Выбрать», ни окна «Фильтр» — действия встают в строку названия перед лупой. --}}
    @php($lone = isset($actions) && ! $views && ! $select && ! ($facets && $facets->all()))
    @if ($search || $sort || isset($add) || $lone)
        <div class="title-actions">
            @if ($lone){{ $actions }}@endif
            @if ($search)<button type="button" class="btn btn-s btn-quiet btn-round shrink-0 toolbar-lens" data-lens-for="{{ $name }}" aria-label="Поиск"><x-ui.icon name="search" class="size-5"/></button>@endif
            {{-- Сортировка — в окне «Фильтр» первой строкой (21.12.2026); кнопкой — только у вкладки без чипов. --}}
            @if ($sort && ! ($facets && $facets->all()))<x-ui.sort :sort="$sort" :url="fn (string $value) => \App\Support\Sort::url($value, 'sort', '/'.ltrim(request()->path(), '/'))" :name="$name"/>@endif
            {{ $add ?? '' }}
        </div>
    @endif
</div>
<x-ui.toolbar rows :tools="false" :sort="$sort" :name="$name" :facets="$facets" :search="$search">
    {{-- «Выбрать» (22.11.2026, начальник: галочки — только после неё, как в iOS) — кружком с галочкой в ряду кнопок за видом
         (16.12.2026, владелец выбрал «А» по макету `notes/mockups/toolbar-2026-12-16.html`: как «Выбрать» в Почте и Фото iOS — кнопка
         бара, а не чип среди фильтров; строка ниже — только чипы, лентой от края до края). Режим выбора списка (`pick_controller#mode`),
         в режиме кружок лаймовый (`btn-accent`). --}}
    {{-- `$lone` внутрь слота не доходит (слот собирается отдельно) — то же условие словами: ряд нужен виду, «Выбрать» или «Фильтру». --}}
    @if ($views || $select || (isset($actions) && ($facets && $facets->all())))
        <x-slot:extra>
            @if ($views)
                <x-ui.view-switch :current="$view" :views="$views"/>
            @endif
            @if ($select)
                <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 toolbar-pick" data-controller="emit" data-action="emit#send" data-emit-event-param="pick:mode" data-pick-toggle aria-pressed="false" aria-label="Выбрать"><x-ui.icon name="done-circle" class="size-5"/></button>
            @endif
            @if ($views || $select || ($facets && $facets->all())){{ $actions ?? '' }}@endif
        </x-slot:extra>
    @endif
</x-ui.toolbar>
