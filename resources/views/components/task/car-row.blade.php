{{-- Строка машины в стопке задач (вариант А макетов, 14.12.2026): фото машины, логотип поставщика перед названием, год серым; ниже — что
     сделать коротко (стопка уже назвала дело) или номер убытка; справа — срок («до 18:00»; просрочено — сколько висит: свежее тёмным,
     дольше трёх суток — красным). Кнопок нет: строка открывает окно машины (CRM — рядом, `Detail`; XCAR Tasks — шторкой страницы CRM).
     `sub` — вторая строка своя (дело менеджера: что сделать), `person` — чьё (имя первым во второй строке). --}}
@props(['task', 'cover' => null, 'crm' => true, 'sub' => null, 'person' => null, 'hidden' => false, 'queue' => null])
@php
    $offer = $task->offer;
    [$when, $tone] = \App\Http\Tasks\TaskController::when($task);
    $year = $offer?->carRecord()->year;
    $sub ??= \App\Http\Tasks\TaskController::short($task);
    $href = $offer ? ($crm ? \App\Support\Detail::url($offer->number, $queue ? ['open' => $queue] : []) : $offer->crmUrl()) : null;
@endphp
@if ($href)
<a href="{{ $href }}" class="row task-car" @if ($crm) data-detail-key="{{ $offer->number }}" data-detail-link data-turbo-frame="detail" data-turbo-prefetch="false" @else data-deal-sheet data-turbo="false" @endif data-search-row data-row-drop @if ($hidden) hidden @endif>
@else
<div class="row task-car" @if ($hidden) hidden @endif>
@endif
    @if ($cover)<img src="{{ $cover }}" alt="" class="task-thumb" decoding="async">@else<span class="task-thumb"></span>@endif
    <span class="min-w-0 flex-1">
        @if ($offer)
            <span class="task-car-name">@if ($offer->vendor)<x-vendor.logo :vendor="$offer->vendor"/>@endif<span class="task-car-title">{{ $offer->title() }}</span>@if ($year)<span class="cell-year">{{ $year }}</span>@endif</span>
        @else
            <span class="task-car-name"><span class="task-car-title">{{ $task->title }}</span></span>
        @endif
        @if ($person || $sub || $offer?->car?->claim_ref)
            <span class="task-car-sub">@if ($person)<span class="text-ink">{{ $person }}</span> @endif{{ $sub ?: $offer?->car?->claim_ref }}</span>
        @endif
    </span>
    @if ($when !== '')<span class="task-when nums {{ $tone }}">{{ $when }}</span>@endif
@if ($href)
</a>
@else
</div>
@endif
