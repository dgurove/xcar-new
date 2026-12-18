{{-- Аватар кабинета в шапке телефона (18.12.2026, владелец: «аватарку „Кабинет“ — в правый верхний угол, как в App Store»;
     по макету `notes/mockups/search-tabbar-2026-12-18.html` выбрал шторку и человечка без фото): отдельный кружок, бейдж —
     сумма пунктов кабинета (`Nav::cabinetBadge`), горит на экранах кабинета. Нажатие — шторка во весь рост, в ней корень
     кабинета ленивым фреймом (`me-sheet-frame`: `cabinet/profile` отдаёт его голым, `x-ui.shell` без шапки и таб-бара). Пункт
     уводит на свой экран, «‹» оттуда возвращает со шторкой (`me_sheet_controller`). --}}
@php
    $user = auth()->user();
    $root = \App\Support\Nav::cabinetRoot();
    $path = '/'.ltrim(request()->path(), '/');
    $here = $path === $root || \App\Support\Nav::inCabinet($path, $user, 'phone');
    $title = \App\Support\Surface::current() === \App\Support\Surface::Crm ? 'Настройки' : 'Кабинет';
@endphp
<div class="contents" data-controller="sheet me-sheet">
    <button type="button" class="header-me" data-me-sheet-target="button" data-action="sheet#open me-sheet#opened" aria-label="{{ $title }}" @if ($here) aria-current="page" @endif>
        {{-- Фото нет — залитый человечек, как был у таба «Кабинет» (16.12.2026), не инициалы. --}}
        @if ($user->avatarUrl())<x-ui.avatar :user="$user" :size="44"/>@else<x-ui.icon name="tab-profile" class="header-me-blank size-[54px] -m-[5px]"/>@endif
        <x-ui.badge :href="$root" :badges="\App\Support\Nav::badges($user)"/>
    </button>
    <x-ui.sheet id="me-sheet" :title="$title" class="sheet-steady-phone me-sheet">
        <turbo-frame id="me-sheet-frame" src="{{ $root }}" loading="lazy" target="_top" data-me-sheet-target="frame" data-action="click->me-sheet#leave" class="flex flex-col gap-4"><x-ui.skeleton :rows="6"/></turbo-frame>
    </x-ui.sheet>
</div>
