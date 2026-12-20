{{-- Поиск в шапке ПК — вход в раздел «Поиск» (18.12.2026, владелец про выпадающий список с вкладками: «фу», «сделай нормально, как
     и на телефоне, на весь экран»): капсула с лупой и подсказкой — ссылка на экран `/search`, там поле само в фокусе; «/» и ⌘K из
     любого места — туда же (global_search_controller, `launch`). Выпадающей выдачи больше нет. --}}
@php $hint = \App\Search\Search::hint(); @endphp
<a href="/search" class="header-btn header-h header-search relative justify-start gap-2 px-3" data-controller="global-search" data-global-search-launch-value="true" aria-keyshortcuts="/ Meta+K">
    <x-ui.icon name="search" class="size-[1.2em] shrink-0 text-ink-muted"/>
    <span class="header-search-hint">{{ $hint }}</span>
</a>
