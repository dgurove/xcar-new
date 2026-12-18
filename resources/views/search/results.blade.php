{{-- Выдача поиска (`Search\Search::for`): группа — мелкая подпись с «Все ›» справа и строки в два этажа. С 18.12.2026 (владелец:
     поиск «некрасиво, надо полностью нормально переделать», по макету `notes/mockups/search-tabbar-2026-12-18.html`) у строки
     картинка слева: снимок машины или силуэт её типа (`Hit::photo`, `Hit::icon`), у людей — кружок с инициалами, у денег, писем,
     вендоров и вывоза — серый значок без подложки (в списках iOS значок строки — сам символ). Совпадение с запросом — начертанием
     600, без заливки (`Term::mark`). У машины во второй строке — номер убытка с логотипом вендора (CRM и парковка) и фраза «где»
     кусками; у незаведённого номера из таблицы Кати — «Завести» справа. Строки и «Все ›» с `data-hit` листаются ↑/↓ и
     открываются Enter (global_search_controller). Одна выдача — выпадающий список ПК, экран поиска телефона, страница `/search`. --}}
@php
    // Запрос, по которому нашлось (`Search::run`): без лишних слов или в другой раскладке — подсветка по нему.
    $t = $term ?? \App\Search\Term::of($q);
    $icons = ['money' => 'cash', 'mail' => 'mail', 'vendors' => 'company', 'transports' => 'logistics'];
@endphp
@if ($groups)
    <div class="search-results">
        @if ($t->raw !== $q)<p class="search-used">Результаты для «{{ $t->raw }}»</p>@endif
        @foreach ($groups as $key => $group)
            <section class="search-group">
                <div class="search-group-head">
                    <span>{{ $group['title'] }}</span>
                    @isset ($group['more'])<a href="{{ $group['more']['href'] }}" class="search-all" data-hit data-turbo-frame="_top">{{ $group['more']['label'] }}<x-ui.chevron class="size-3.5"/></a>@endisset
                </div>
                <div class="search-rows">
                    @foreach ($group['rows'] as $hit)
                        <div class="search-hit">
                            <a href="{{ $hit->href }}" class="search-link" data-hit data-turbo-frame="_top" @if ($hit->external) data-turbo="false" @endif>
                                @if ($hit->photo || $hit->car)
                                    <span class="search-pic" data-cat="{{ $hit->icon }}"><x-offer.photo :media="$hit->photo" :cat="$hit->icon" sizes="44px"/></span>
                                @elseif ($key === 'people')
                                    <span class="search-pic is-round"><x-ui.avatar :name="$hit->title" :size="44"/></span>
                                @elseif ($icon = $icons[$key] ?? $hit->icon)
                                    <span class="search-pic is-icon"><x-ui.icon :name="$icon" class="size-6"/></span>
                                @endif
                                <span class="search-text">
                                    <span class="search-title">{{ $t->mark($hit->title) }}</span>
                                    @if (($hit->ref && $hit->ref !== $hit->title) || $hit->line)
                                        <span class="search-line">
                                            @if ($hit->ref && $hit->ref !== $hit->title)<span class="search-ref"><x-vendor.ref :vendor-id="$hit->vendorId" :ref="$t->mark($hit->ref)"/></span>@endif
                                            @foreach ($hit->line as $part)<span>{{ $part }}</span>@endforeach
                                        </span>
                                    @endif
                                </span>
                            </a>
                            @if ($hit->action)
                                <form method="post" action="{{ $hit->action['url'] }}" data-turbo-frame="_top" class="search-do">@csrf<button class="pill pill-accent">{{ $hit->action['label'] }}</button></form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
@elseif (mb_strlen($q) >= 2)
    <p class="search-none">Ничего не нашлось</p>
@endif
