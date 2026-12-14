{{-- Вид списка: круглая кнопка с иконкой текущего вида, по нажатию — меню
     «Лентами · Плитками · Строками · Таблицей · Подробной таблицей» (x-ui.menu). «Лентами» — только у списков с пачками
     (`:views="ListView::SHELVED"`, 15.10.2026), «Плитками» — та же карточка обычной сеткой. Подробная на телефоне — все столбцы ПК, на ПК —
     все столбцы и рядом с открытой карточкой (краткая тогда прячет `col-detail-hide`).
     Пока вид не выбран, его решает ширина экрана: две кнопки, видна одна. views — какие виды есть. Без предзагрузки:
     на сайте вид помнится (`ListPrefs`), а предзагрузку при наведении он принял бы за выбор. --}}
@props(['views' => \App\Support\ListView::ALL, 'current' => false])
@php
    use App\Support\ListView;
    // current — вид, которым список открыт (ListView::pick): длинный без выбора — таблицей.
    $current = $current === false ? ListView::fromRequest(request()) : $current;
    $path = '/'.ltrim(request()->path(), '/');
    // Без `rows` (сколько строк или плиток догружено — `Portion`, `PagePart`): у другого вида свой счёт с начала.
    $url = fn (string $v) => $path.'?'.http_build_query(array_merge(\Illuminate\Support\Arr::except(request()->query(), [\App\Support\Portion::ROWS, \App\Support\Portion::PART, 'page']), [ListView::PARAM => $v]));
    $all = ['shelf' => ['Лентами', 'view-shelves'], 'grid' => ['Плитками', 'view-grid'], 'list' => ['Строками', 'view-list'], 'table' => ['Таблицей', 'view-table'], 'wide' => ['Подробной таблицей', 'view-wide']];
    // Подробная без краткой не бывает: это та же таблица.
    $views = in_array(ListView::TABLE, $views, true) ? $views : array_diff($views, [ListView::WIDE]);
    $items = array_intersect_key($all, array_flip($views));
    // Без выбора — на телефоне строки, от 640 плитки (если плиток нет — строки).
    $shown = match (true) {
        (bool) $current => [$current => ''],
        isset($items['grid']) => ['list' => 'sm:hidden', 'grid' => 'hidden sm:inline-flex'],
        default => ['list' => ''],
    };
    // Кроме подробной выбирать нечего (счета — только таблицей) — на ПК, где подробной нет, кнопки нет вовсе.
    $phoneOnly = count(array_diff(array_keys($items), [ListView::WIDE])) < 2;
    if ($phoneOnly) {
        $shown = [$current === ListView::WIDE ? ListView::WIDE : ListView::TABLE => 'sm:hidden'];
    }
    $id = 'view-'.substr(md5($path), 0, 6);
@endphp
<div class="contents" data-controller="menu">
    @foreach ($shown as $view => $class)
        <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 {{ $class }}" data-action="menu#toggle" aria-label="Вид списка" aria-haspopup="menu" aria-controls="{{ $id }}"><x-ui.icon :name="$all[$view][1]" class="size-5"/></button>
    @endforeach
    <div id="{{ $id }}" class="menu" popover data-menu-target="list" role="menu">
        @foreach ($items as $view => [$label, $icon])
            <a href="{{ $url($view) }}" @class(['menu-item', 'sm:hidden' => $view === ListView::WIDE && $phoneOnly]) role="menuitem" data-turbo-action="replace" data-turbo-prefetch="false" data-action="menu#close" @if ($view === $current || (!$current && array_key_first($shown) === $view && count($shown) === 1)) aria-current="true" @endif><x-ui.icon :name="$icon" class="size-5"/>{{ $label }}</a>
        @endforeach
    </div>
</div>
