{{-- Заголовок стопки задач (14.12.2026): серый значок дела (красная точка — есть срочное), подпись глаголом, под ней фото машин стопки и
     сколько висит самое давнее просроченное; справа число и «›». Нажатие раскрывает машины — и у пачки (16.12.2026: ссылки во вкладку нет).
     `nav` — строка левой колонки на ПК (без фото). Стопка человека («Менеджеры») — аватар и имя вместо значка и дела. --}}
{{-- link — стопка ведёт дальше, а не раскрывается («Сотрудники»: человек — его задачи по делу, 14.12.2026). --}}
@props(['stack', 'covers' => [], 'open' => false, 'nav' => false, 'crm' => true, 'link' => null])
@php
    $kind = $stack['kind'];
    $user = $stack['user'] ?? null;
    $href = $link;
    $thumbs = $nav ? collect() : collect(($stack['peek'] ?? []) ?: $stack['tasks']->pluck('offer_id'))->map(fn ($id) => $id === null ? null : ($covers[$id] ?? null))->filter()->unique()->take(4);
    $oldest = $stack['oldest'];
    [$age, $tone] = $oldest ? \App\Http\Tasks\TaskController::when($oldest) : ['', ''];
    $quiet = $stack['tasks']->every(fn ($t) => $t->quiet);
@endphp
@if ($href)
<a href="{{ $href }}" {{ $attributes->class(['row task-head', 'is-quiet' => $quiet, 'is-nav side-nav-item' => $nav]) }}>
@else
<button type="button" {{ $attributes->class(['row task-head', 'is-quiet' => $quiet, 'is-nav side-nav-item' => $nav, 'is-open' => $open]) }} data-action="task-stacks#toggle" data-key="{{ $stack['key'] }}">
@endif
    @if ($user)
        <span class="task-avatar"><x-ui.avatar :user="$user" :size="$nav ? 32 : 36"/></span>
    @else
        <x-ui.row-icon @class(['!size-8' => $nav])>
            <x-ui.icon :name="$stack['icon'] ?? $kind->icon()" @class(['size-5' => ! $nav, 'size-[18px]' => $nav])/>
            @if ($stack['urgent'])<span class="task-dot"></span>@endif
        </x-ui.row-icon>
    @endif
    <span class="min-w-0 flex-1">
        <span class="task-head-title">{{ $user ? $user->name : ($stack['title'] ?? $kind->stack()) }}</span>
        {{-- Сколько у сотрудника отложено (22.12.2026) — админу видно, что прячут. --}}
        @if ($user && ! empty($stack['snoozed']))<span class="task-head-sub">отложено {{ $stack['snoozed'] }}</span>@endif
        @if (! $nav && ($thumbs->isNotEmpty() || $age !== ''))
            <span class="task-head-sub">@if ($thumbs->isNotEmpty())<span class="task-thumbs">@foreach ($thumbs as $src)<img src="{{ $src }}" alt="" decoding="async">@endforeach</span>@endif{{ "" }}@if ($age !== '')<span class="nums {{ $tone }}">{{ $age }}</span>@endif</span>
        @endif
    </span>
    <span class="task-head-n nums">{{ $stack['count'] }}</span>
    <x-ui.icon name="next" class="task-chev size-4 shrink-0"/>
@if ($href)
</a>
@else
</button>
@endif
