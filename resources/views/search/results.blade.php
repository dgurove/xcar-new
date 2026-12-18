{{-- Выдача поиска (`Search\Results`, 18.12.2026 по макету `notes/mockups/search-section-2026-12-18.html`): над группами — вкладки
     «Все» и групп с числом строк (`x-ui.segments`, только когда групп больше одной). Во «Все» — «Лучшее совпадение» крупной карточкой
     (номер убытка, VIN или номер предложения совпал целиком у одной машины), дальше группы: мелкая подпись, «Все ›» — вкладка
     группы, первые строки. Во вкладке группы — все её строки и в конце переход в раздел с тем же запросом. Вкладки и «Все ›»
     переключают выдачу на месте (фрейм `search-body`, адрес — заменой). Строки и «Все ›» с `data-hit` листаются ↑/↓ и открываются
     Enter (global_search_controller). --}}
@php
    // Запрос, по которому нашлось (`Search::run`): без лишних слов или в другой раскладке — подсветка по нему.
    $t = $results->term;
@endphp
@if ($results->groups)
    <div class="search-results">
        @if ($t->raw !== $q)<p class="search-used">Результаты для «{{ $t->raw }}»</p>@endif
        @if ($tabs = $results->tabs())
            <x-ui.segments class="search-tabs">
                <x-ui.seg :href="$results->url()" :current="$results->group === null" data-turbo-frame="search-body" data-turbo-action="replace">Все</x-ui.seg>
                @foreach ($tabs as $key => $tab)
                    <x-ui.seg :href="$results->url($key)" :current="$results->group === $key" data-turbo-frame="search-body" data-turbo-action="replace">{{ $tab['title'] }} <span class="nums">{{ $tab['count'] }}</span></x-ui.seg>
                @endforeach
            </x-ui.segments>
        @endif
        @if ($results->top)
            <section class="search-group">
                <div class="search-group-head"><span>Лучшее совпадение</span></div>
                @include('search.top-hit', ['hit' => $results->top, 't' => $t])
            </section>
        @endif
        @foreach ($results->shown as $key => $group)
            <section class="search-group">
                @if ($results->group === null)
                    <div class="search-group-head">
                        <span>{{ $group['title'] }}</span>
                        @if ($group['cut'])<a href="{{ $results->url($key) }}" class="search-all" data-hit data-turbo-frame="search-body" data-turbo-action="replace">Все<x-ui.chevron class="size-3.5"/></a>@endif
                    </div>
                @endif
                <div class="search-rows">
                    @foreach ($group['rows'] as $hit)
                        @include('search.hit', ['hit' => $hit, 'key' => $key, 't' => $t])
                    @endforeach
                    @if ($results->group !== null && isset($group['more']))
                        <div class="search-hit">
                            <a href="{{ $group['more']['href'] }}" class="search-link search-more" data-hit data-turbo-frame="_top"><span class="search-text"><span class="search-title">{{ $group['more']['label'] }}</span></span><x-ui.chevron class="size-3.5"/></a>
                        </div>
                    @endif
                </div>
            </section>
        @endforeach
    </div>
@elseif (mb_strlen($q) >= 2)
    <p class="search-none">Ничего не нашлось</p>
@endif
