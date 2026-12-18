{{-- Поиск в шапке ПК — один на три хоста (`Search\Search::for`, global_search_controller): поле с выпадающей выдачей. Подсказка —
     что здесь ищут. На телефоне поиск с 18.12.2026 — кружком справа от таб-бара и своим экраном (`x-search.screen`). --}}
@php $hint = \App\Search\Search::hint(); @endphp
<div class="relative" data-controller="global-search" data-action="click->global-search#picked">
    <form method="get" action="/search" class="header-btn header-h header-search relative justify-start px-3" role="search">
        <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
        <input type="search" name="q" placeholder="{{ $hint }}" class="w-28 sm:w-36 lg:w-52" autocomplete="off" aria-label="Поиск" aria-keyshortcuts="/ Meta+K"
               data-global-search-target="input" data-action="input->global-search#input focus->global-search#focus keydown->global-search#keydown">
    </form>
    <div class="search-pop" hidden data-global-search-target="pop">
        <div class="pills" data-global-search-target="recent" hidden></div>
        <turbo-frame id="global-search" target="_top" data-global-search-target="frame"></turbo-frame>
    </div>
</div>
