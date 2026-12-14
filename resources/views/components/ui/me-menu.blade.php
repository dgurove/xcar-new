{{-- Аватар в ряду заголовка там, где шапки нет: партнёр (08.11.2026), XCAR Chat и XCAR Mail (20.11.2026). Меню — кто он (и чей, у
     поставщика), «Профиль», в XCAR Chat ещё «Уведомления», тема, «Выйти». --}}
@props(['menu' => 'me-menu'])
@php $me = auth()->user(); @endphp
<div class="contents" data-controller="menu">
    <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 !p-0" data-action="menu#toggle" aria-haspopup="menu" aria-controls="{{ $menu }}" aria-label="{{ $me->name }}">
        <x-ui.avatar :user="$me" :size="36"/>
    </button>
    <div id="{{ $menu }}" class="menu" popover data-menu-target="list" data-align="end" role="menu">
        <div class="menu-group">
            <div class="flex flex-col px-4 pb-2.5 pt-3">
                <span class="font-semibold">{{ $me->name }}</span>
                @if ($me->vendor)<span class="text-sm text-ink-muted">{{ $me->vendor->name }}</span>@endif
            </div>
        </div>
        <div class="menu-group">
            <a href="/account" class="menu-item" role="menuitem"><x-ui.icon name="person" class="size-5 text-ink-muted"/>Профиль</a>
            {{-- В XCAR Chat и XCAR Mail — и уведомления: какие темы и куда (пуш, Telegram); в XCAR Tasks лента и есть дом. --}}
            @if (\App\Support\Surface::current()->single() && ! \App\Notifications\TasksView::here())<a href="/account/notifications" class="menu-item" role="menuitem"><x-ui.icon name="notifications" class="size-5 text-ink-muted"/>Уведомления</a>@endif
            <button type="button" class="menu-item" role="menuitem" data-controller="theme" data-action="theme#toggle"><x-ui.icon name="theme-light" class="on-light size-5 text-ink-muted"/><x-ui.icon name="theme-dark" class="on-dark size-5 text-ink-muted"/>Тема</button>
            <form method="post" action="/logout" class="contents">@csrf<button type="submit" class="menu-item" role="menuitem"><x-ui.icon name="logout" class="size-5 text-ink-muted"/>Выйти</button></form>
        </div>
    </div>
</div>
