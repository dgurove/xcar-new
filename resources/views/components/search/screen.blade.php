{{-- Поиск на телефоне (18.12.2026, владелец: «поиск — в нижний тулбар справа, и доработать капитально: сейчас уродство»; по
     макету `notes/mockups/search-tabbar-2026-12-18.html` выбрал низ «Б», как в Почте iOS 26). Кружок-лупа справа от капсулы
     таб-бара; нажатие — экран поиска поверх страницы, таб-бар уходит: крупный «Поиск», до ввода «Недавние» строками (запросы и
     открытые из поиска машины), выдача — тот же кусок `search/results`, что у ПК. Внизу поле капсулой у клавиатуры и «×» —
     закрыть. Шторки больше нет: поле не прыгает с клавиатурой, слой стоит на месте (`search_screen_controller`, `keyboard.js`).
     Постоянный узел: набранное и выдача переживают переход и возврат. На ПК поиска здесь нет — поле в шапке (`x-search.box`). --}}
@php $hint = \App\Search\Search::hint(); @endphp
<div id="search-dock" class="search-dock" data-turbo-permanent data-controller="search-screen global-search" data-global-search-hotkey-value="false" data-action="click->global-search#picked keydown.esc->search-screen#close">
    <button type="button" class="tabbar-search" data-search-screen-target="orb" data-action="search-screen#open" aria-label="Поиск"><x-ui.icon name="search" class="size-[25px]"/></button>
    <div class="search-screen" data-search-screen-target="layer" role="dialog" aria-label="Поиск" hidden>
        <div class="search-screen-scroll" data-search-screen-target="scroll">
            <h1 class="search-screen-title">Поиск</h1>
            <div class="search-recent" data-global-search-target="recent" data-rows hidden></div>
            <turbo-frame id="global-search-phone" target="_top" class="block" data-global-search-target="frame"></turbo-frame>
        </div>
        <div class="search-screen-bar">
            <form method="get" action="/search" class="search-screen-field" role="search">
                <x-ui.icon name="search" class="size-5 shrink-0"/>
                <input type="search" name="q" placeholder="{{ $hint }}" enterkeyhint="search" autocomplete="off" autocorrect="off" spellcheck="false" aria-label="Поиск"
                       data-global-search-target="input" data-action="input->global-search#input keydown->global-search#keydown">
                <button type="button" class="search-screen-clear" data-global-search-target="clear" data-action="global-search#clear" aria-label="Очистить" hidden><x-ui.icon name="close" class="size-3"/></button>
            </form>
            <button type="button" class="search-screen-close" data-action="search-screen#close" aria-label="Закрыть поиск"><x-ui.icon name="close" class="size-5"/></button>
        </div>
    </div>
</div>
