{{-- Заголовок стопки задач (14.12.2026): серый значок дела (красная точка — есть срочное), подпись глаголом, под ней фото машин стопки и
     сколько висит самое давнее просроченное; справа число и «›». Пачка — ссылка на свою вкладку, стопка — раскрывает машины.
     `nav` — строка левой колонки на ПК (без фото). Стопка человека («Менеджеры») — аватар и имя вместо значка и дела. --}}
{{-- link — стопка ведёт дальше, а не раскрывается («Сотрудники»: человек — его задачи по делу, 14.12.2026). --}}
@props(['stack', 'covers' => [], 'open' => false, 'nav' => false, 'crm' => true, 'link' => null])
@php
    $kind = $stack['kind'];
    $user = $stack['user'] ?? null;
    $batch = ! $user && $kind->batch();
    $href = $link ?? ($batch ? ($crm ? ($stack['tasks']->first()->action['href'] ?? '/offers') : \App\Support\Surface::Crm->url($stack['tasks']->first()->action['href'] ?? '/offers')) : null);
    $thumbs = $nav || $batch ? collect() : $stack['tasks']->map(fn ($t) => $covers[$t->offer_id] ?? null)->filter()->unique()->take(4);
    $oldest = $stack['oldest'];
    [$age, $tone] = $oldest ? \App\Http\Tasks\TaskController::when($oldest) : ['', ''];
    $quiet = $stack['tasks']->every(fn ($t) => $t->quiet);
@endphp
@if ($href)
<a href="{{ $href }}" @if (! $crm && ! $link) data-deal-sheet data-turbo="false" @endif {{ $attributes->class(['row task-head', 'is-quiet' => $quiet, 'is-nav side-nav-item' => $nav]) }}>
@else
<button type="button" {{ $attributes->class(['row task-head', 'is-quiet' => $quiet, 'is-nav side-nav-item' => $nav, 'is-open' => $open]) }} data-action="task-stacks#toggle" data-key="{{ $stack['key'] }}">
@endif
    @if ($user)
        <span class="task-avatar"><x-ui.avatar :user="$user" :size="$nav ? 32 : 36"/></span>
    @else
        <x-ui.row-icon @class(['!size-8' => $nav])>
            <x-ui.icon :name="$kind->icon()" @class(['size-5' => ! $nav, 'size-[18px]' => $nav])/>
            @if ($stack['urgent'])<span class="task-dot"></span>@endif
        </x-ui.row-icon>
    @endif
    <span class="min-w-0 flex-1">
        <span class="task-head-title">{{ $user ? $user->name : $kind->stack() }}</span>
        @if (! $nav && ($thumbs->isNotEmpty() || $age !== ''))
            <span class="task-head-sub">@if ($thumbs->isNotEmpty())<span class="task-thumbs">@foreach ($thumbs as $src)<img src="{{ $src }}" alt="" decoding="async">@endforeach</span>@endif{{ "" }}@if ($age !== '')<span class="nums {{ $tone }}">{{ $age }}</span>@endif</span>
        @endif
    </span>
    <span class="task-head-n nums">{{ $stack['count'] }}</span>
    <x-ui.icon name="chevron-right" class="task-chev size-4 shrink-0"/>
@if ($href)
</a>
@else
</button>
@endif
