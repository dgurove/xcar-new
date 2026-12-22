{{-- Лента уведомлений — одна на CRM, сайт и XCAR Tasks (29.11.2026): строки, фильтры, «Всё прочитано», настройки. Строка со сделкой
     открывает её шторкой поверх ленты (`TasksView::sheet`, `x-ui.deal-sheet`): в Tasks — всё, в CRM и на сайте — сделка и машина. --}}
{{-- Первая строка — вход в настройки. «Всё прочитано» — в подписи первого дня, когда есть что:
     своей строкой над фильтром она к нему липла (22.12.2026). --}}
<a href="/account/notifications/settings" class="list">
    <span class="row">
        <x-ui.row-icon name="settings" size="s"/>
        <span class="min-w-0 flex-1">Настройки уведомлений</span>
        <x-ui.chevron/>
    </span>
</a>

{{-- Фильтр (18.11.2026): все, «Ждут нас» (важные, непрочитанные — числом), непрочитанные. --}}
<x-ui.segments>
    <x-ui.seg href="/account/notifications" :current="$show === 'all'">Все</x-ui.seg>
    <x-ui.seg href="/account/notifications?show=ours" :current="$show === 'ours'">Ждут нас @if ($counts['ours'])<span class="nums">{{ $counts['ours'] }}</span>@endif</x-ui.seg>
    <x-ui.seg href="/account/notifications?show=unread" :current="$show === 'unread'">Непрочитанные @if ($counts['unread'])<span class="nums">{{ $counts['unread'] }}</span>@endif</x-ui.seg>
</x-ui.segments>
@if ($items->isEmpty())
    <x-ui.empty>{{ $show === 'all' ? 'Уведомлений пока нет' : 'Здесь пусто' }}</x-ui.empty>
@else
    {{-- Группами по дням: у строки только время. --}}
    @foreach ($items->getCollection()->groupBy(fn ($i) => \App\Notifications\NoticeFaces::day($i->created_at)) as $day => $group)
        <section>
            <div class="list-head flex items-baseline justify-between">
                <h2 class="font-normal">{{ $day }}</h2>
                @if ($loop->first && $unread)<form method="post" action="/account/notifications/read">@csrf<button class="list-cap-act"><x-ui.icon name="done" class="size-4"/><span class="self-baseline">Всё прочитано</span></button></form>@endif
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
