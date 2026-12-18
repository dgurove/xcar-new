{{-- Поле раздела «Поиск» (18.12.2026, как поле App Store): серая капсула под заголовком — лупа, подсказка, «×» с первым знаком.
     В фокусе или с запросом справа «Отмена» (`data-active`): стирает запрос, прячет клавиатуру, на экране снова история.
     Внутри `data-controller="global-search"`. --}}
@props(['hint', 'value' => ''])
<div class="search-bar" data-global-search-target="bar" @if ($value !== '') data-active @endif>
    <form method="get" action="/search" class="search-field" role="search">
        <x-ui.icon name="search" class="size-[18px] shrink-0"/>
        <input type="search" name="q" value="{{ $value }}" placeholder="{{ $hint }}" enterkeyhint="search" autocomplete="off" autocorrect="off" spellcheck="false" aria-label="Поиск"
               data-global-search-target="input" data-action="input->global-search#input keydown->global-search#keydown focus->global-search#activate">
        <button type="button" class="search-field-x" data-global-search-target="clear" data-action="global-search#clear" aria-label="Очистить" @if ($value === '') hidden @endif><x-ui.icon name="close" class="size-2.5"/></button>
    </form>
    <button type="button" class="search-cancel" data-action="global-search#cancel">Отмена</button>
</div>
