{{-- История поиска (`Search\Recent`, 18.12.2026, владелец выбрал вариант А макета): «Недавно открытые» — лентой вбок с кадром
     (у людей — кружок с инициалами, у остального — значок), «Недавние запросы» — строками с лупой; строку запроса смахивают влево
     («Удалить», Turbo Stream убирает её на месте), у группы — «Очистить». Пусто — ничего: пустой блок не рисуется. --}}
@php
    $hits = $recents['hits'];
    $queries = $recents['queries'];
@endphp
@if ($hits->isNotEmpty())
    <section class="search-group">
        <div class="search-group-head">
            <span>Недавно открытые</span>
            <form method="post" action="/search/recents?kind=hit">@csrf @method('delete')<button type="submit" class="search-all">Очистить</button></form>
        </div>
        <div class="search-strip">
            @foreach ($hits as $r)
                <a href="{{ $r->href }}" class="search-tile" data-turbo-frame="_top" @if (str_starts_with((string) $r->href, 'http')) data-turbo="false" @endif>
                    <span @class(['search-tile-pic', 'is-icon' => ! $r->photo])>
                        @if ($r->photo)
                            <img src="{{ $r->photo }}" alt="" decoding="async" data-photo @if ($r->icon) data-cat="{{ $r->icon }}" @endif>
                        @elseif ($r->isPerson())
                            <x-ui.avatar :name="$r->title" :size="60"/>
                        @else
                            <x-ui.icon :name="$r->icon ?: 'search'" class="size-10"/>
                        @endif
                    </span>
                    <span class="search-tile-title">{{ $r->title }}</span>
                    @if ($r->sub)<span class="search-tile-sub">{{ $r->sub }}</span>@endif
                </a>
            @endforeach
        </div>
    </section>
@endif
@if ($queries->isNotEmpty())
    <section class="search-group">
        <div class="search-group-head">
            <span>Недавние запросы</span>
            <form method="post" action="/search/recents?kind=query">@csrf @method('delete')<button type="submit" class="search-all">Очистить</button></form>
        </div>
        <div class="search-rows is-queries">
            @foreach ($queries as $r)
                <x-ui.swipe class="search-swipe" id="recent-{{ $r->id }}">
                    <a href="/search?q={{ urlencode($r->title) }}" class="search-link" data-action="global-search#pick:prevent" data-global-search-q-param="{{ $r->title }}">
                        <span class="search-pic is-query"><x-ui.icon name="search" class="size-[18px]"/></span>
                        <span class="search-text"><span class="search-title">{{ $r->title }}</span></span>
                    </a>
                    <x-slot:actions>
                        <form method="post" action="/search/recents/{{ $r->id }}">@csrf @method('delete')<button type="submit" class="swipe-btn swipe-btn-danger">Удалить</button></form>
                    </x-slot:actions>
                </x-ui.swipe>
            @endforeach
        </div>
    </section>
@endif
