{{-- Кабинет. ПК: колонка пилюль (лента на md–lg) — только то, чего нет в шапке (Nav::cabinetFor 'desktop'),
     и только на экранах этих пилюль; раздел шапки (Вендоры, сделка) — полноширинный экран с h1, как шелл.
     Телефон: пилюль нет — разделы кабинета меню строками на его корне (cabinet/profile), экран раздела со своим h1
     и «Назад» в шапке (Nav::phoneBack); :phone-heading="false" — экран, где имя уже крупно в шапке-контакте. «Назад» вложенных экранов (:back) на ПК — ссылкой в колонке содержимого. --}}
@props(['title', 'heading' => null, 'back' => null, 'root' => false, 'phoneHeading' => null, 'detail' => null])
@php
    use App\Support\Nav;
    $user = auth()->user();
    $path = '/'.ltrim(request()->path(), '/');
    $groups = Nav::cabinetFor($user, 'desktop');
    $pills = Nav::inCabinet($path, $user, 'desktop');
    $back = $back === false ? null : ($back ?? Nav::backFor($path, $user));
    $phoneBack = $back ?? Nav::phoneBack($path, $user);
    $heading ??= $title;
    // Партнёр (08.11.2026): шапки и таб-бара нет — «‹» к списку в ряду заголовка, и на корне тоже, иначе из профиля не уйти.
    // XCAR Chat и XCAR Mail (20.11.2026, владелец: «кнопки назад нет, если в кабинет свой зайти») — так же: «‹» к чатам или почте.
    $surface = \App\Support\Surface::current();
    $partner = $surface === \App\Support\Surface::Partner || $surface->single();
    if ($partner) {
        $home = match ($surface) {
            \App\Support\Surface::Chat => ['Чаты', $surface->home()],
            \App\Support\Surface::Mail => ['Почта', $surface->home()],
            \App\Support\Surface::Pay => ['Оплаты', \App\Billing\PayView::home()],
            \App\Support\Surface::Tasks => ['Уведомления', '/account/notifications'],
            default => ['Предложения', '/offers'],
        };
        $back = $back && $back[1] !== '/account' ? $back : $home;
        $phoneBack = $back;
        $root = false;
        $pills = false; // один раздел — колонки пилюль с одним «Профилем» нет
    }
@endphp
{{-- Шелл рисует «назад» в шапке телефона. h1 — на телефоне всегда, кроме корня (там карточка профиля); на ПК — только
     без пилюль: с ними раздел называет текущая пилюля. --}}
<x-ui.shell :title="$title" :heading="$root && $pills ? false : $heading" :back="$back ?? false" :phone-back="$phoneBack" :back-row="$partner" :phone-heading="$phoneHeading ?? ! $root" :desktop-heading="! $pills" :detail="$detail">
    {{-- Кнопки справа от h1 — слот шелла как есть (сортировка «Оплат» на телефоне). --}}
    @isset($actions)
        <x-slot:actions class="{{ $actions->attributes->get('class') }}">{{ $actions }}</x-slot:actions>
    @endisset
    <div @class(['grid gap-4', 'lg:grid-cols-[15rem_minmax(0,56rem)] lg:gap-6' => $pills]) data-title-anchor>
        @if ($pills)
            {{-- min-w-0 обязателен: иначе лента шире экрана растягивает колонку сетки. --}}
            <nav class="min-w-0 max-md:hidden lg:self-start" aria-label="Разделы кабинета">
                {{-- ПК (от lg) — колонкой, как левая колонка задач (14.12.2026, владелец: «мне понравилось, как ты в задачах сделал»):
                     серый кружок значка, подпись слева, текущий — белой плашкой, группа — 13 серым (`.side-nav`). --}}
                <div class="side-nav max-lg:hidden">
                    @foreach ($groups as $group => $links)
                        @if ($group !== '' && count($groups) > 1)<div class="side-nav-head">{{ $group }}</div>@endif
                        @foreach ($links as $link)
                            <a href="{{ $link['href'] }}" class="row side-nav-item" data-turbo-action="replace" @if (Nav::isCurrentLink($link, $path)) aria-current="true" @endif @if (str_starts_with($link['href'], 'http')) data-turbo="false" @endif><x-ui.row-icon :name="$link['icon']" size="s"/><span class="min-w-0 flex-1 leading-snug">{{ $link['label'] }}</span></a>
                        @endforeach
                    @endforeach
                </div>
                {{-- md–lg — лентой пилюль вбок. --}}
                <div class="cabinet-pills -mx-4 flex snap-x snap-mandatory gap-1.5 overflow-x-auto px-4 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden lg:hidden">
                    <div class="segments">
                        @foreach ($groups as $group => $links)
                            @if ($group !== '' && count($groups) > 1)<span class="hidden pb-1 pl-5 pt-3 text-xs uppercase tracking-wide text-ink-muted first:pt-0 lg:block">{{ $group }}</span>@endif
                            @foreach ($links as $link)
                                <a href="{{ $link['href'] }}" class="pill pill-lg" data-turbo-action="replace" @if (Nav::isCurrentLink($link, $path)) aria-current="true" @endif @if (str_starts_with($link['href'], 'http')) data-turbo="false" @endif>{{ $link['label'] }}</a>
                            @endforeach
                        @endforeach
                    </div>
                </div>
            </nav>
        @endif
        <div class="flex min-w-0 flex-col gap-4">
            {{-- Ссылка «‹ Раздел» — только когда заголовка с круглой «назад» над колонкой нет (экран с пилюлями). --}}
            @if ($back && $pills)
                <a href="{{ $back[1] }}" class="hidden w-fit items-center gap-1 text-sm text-ink-muted transition-colors hover:text-ink md:inline-flex" data-controller="back" data-action="back#go" data-turbo-action="replace"><x-ui.icon name="back" class="size-4"/>{{ $back[0] }}</a>
            @endif
            {{ $slot }}
        </div>
    </div>
</x-ui.shell>
