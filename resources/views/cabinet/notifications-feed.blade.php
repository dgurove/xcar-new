{{-- Лента уведомлений — одна на CRM, сайт и XCAR Tasks (29.11.2026): строки, фильтры, «Всё прочитано», настройки. Строка со сделкой
     открывает её шторкой поверх ленты (`TasksView::sheet`, `x-ui.deal-sheet`): в Tasks — всё, в CRM и на сайте — сделка и машина. --}}
{{-- Настройки — шестерёнкой справа от заголовка (22.12.2026, владелец: «не строкой, а круглой кнопкой, так логичнее»); в Tasks
     за ней аватар. --}}
<div class="title-row title-row--app !mb-0">
    <h1 class="head-title text-xl sm:text-2xl">Уведомления</h1>
    <span class="ml-auto flex shrink-0 items-center gap-2">
        <a href="/account/notifications/settings" class="btn btn-s btn-quiet btn-round" aria-label="Настройки уведомлений" title="Настройки уведомлений"><x-ui.icon name="settings" class="size-5"/></a>
        @if (\App\Notifications\TasksView::here())<x-ui.me-menu/>@endif
    </span>
</div>
{{-- Фильтр (18.11.2026): все, «Ждут нас» (важные, непрочитанные — числом), непрочитанные. --}}
<x-ui.segments>
    <x-ui.seg href="/account/notifications" :current="$show === 'all'">Все</x-ui.seg>
    <x-ui.seg href="/account/notifications?show=ours" :current="$show === 'ours'">Ждут нас @if ($counts['ours'])<span class="nums">{{ $counts['ours'] }}</span>@endif</x-ui.seg>
    <x-ui.seg href="/account/notifications?show=unread" :current="$show === 'unread'">Непрочитанные @if ($counts['unread'])<span class="nums">{{ $counts['unread'] }}</span>@endif</x-ui.seg>
</x-ui.segments>
@if ($items->isEmpty())
    <x-ui.empty>{{ $show === 'all' ? 'Уведомлений пока нет' : 'Здесь пусто' }}</x-ui.empty>
@else
    {{-- Группами по дням: у строки только время. «Всё прочитано» — кнопкой справа от первого дня, когда есть что. --}}
    @foreach ($items->getCollection()->groupBy(fn ($i) => \App\Notifications\NoticeFaces::day($i->created_at)) as $day => $group)
        <section>
            @php $read = $loop->first && $unread; @endphp
            <div @class(['list-head flex items-center justify-between', '!pb-3 !pr-0' => $read])>
                <h2 class="font-normal">{{ $day }}</h2>
                @if ($read)<form method="post" action="/account/notifications/read">@csrf<button class="btn btn-s btn-quiet"><x-ui.icon name="done" class="size-4"/>Всё прочитано</button></form>@endif
            </div>
            <div class="list" data-fresh-on-back>
                @foreach ($group as $item)
                    @include('cabinet.notification-row')
                @endforeach
            </div>
        </section>
    @endforeach
    <x-ui.pager :of="$items" :sizes="[]"/>
@endif
@unless (\App\Support\DealSheet::here())<x-ui.deal-sheet/>@endunless
