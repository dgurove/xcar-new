{{-- Раздел «Поиск» (18.12.2026, владелец по снимку App Store: «отдельным полноценным разделом»; макет
     `notes/mockups/search-section-2026-12-18.html`, пустой экран — вариант А): заголовок, поле под ним (`x-search.field`), ниже
     тело — история (`search/recents`) или выдача (`search/results`) во фрейме `search-body`. Набор меняет фрейм и адрес
     (`global_search_controller`, `lib/address.js`): «Назад» возвращает ту же выдачу, таб — чистый поиск. Повторное нажатие на таб —
     клавиатура в поле (`tabbar_controller`, событие `search:focus`). На ПК — тот же экран во всю ширину (вход — капсула в шапке,
     «/» и ⌘K), поле сразу в фокусе. --}}
<x-ui.shell title="Поиск">
    <div class="search-page" data-search-page data-controller="global-search"
         data-action="click->global-search#picked search:focus@window->global-search#summon">
        <x-search.field :hint="\App\Search\Search::hint()" :value="$q"/>
        <turbo-frame id="search-body" target="_top" class="search-body" data-global-search-target="frame">@include('search.body', ['frame' => 'search-body'])</turbo-frame>
    </div>
</x-ui.shell>
