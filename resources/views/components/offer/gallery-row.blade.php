{{-- Строка CRM «Галереи» (08.10.2026): черновик в окне показа. Название в два этажа; на ПК — вендор с номером убытка,
     город, «Появилось» (gallery_from), «Осталось» (таймер до gallery_until, оранжевый в последние сутки; окно кончилось —
     до какого числа висело, черновик ушёл дальше — его состояние), интерес числом и время последнего отклика. Телефон —
     справа интерес, под ним сколько осталось. Столбцы — `GalleryController::table`. --}}
@props(['offer', 'table'])
@php
    use App\Offers\OfferState;
    $n = $offer->number;
    $live = $offer->isGallery();
    $count = (int) ($offer->interests_count ?? $offer->interests()->count());
    $last = $offer->interest_at ?? ($count ? $offer->interests()->max('created_at') : null);
    $last = $last ? \Illuminate\Support\Carbon::parse($last) : null;
    $gone = $offer->state === OfferState::Draft ? 'закрыта '.\App\Support\Ago::day($offer->gallery_until, true) : $offer->crmTab();
@endphp
<tr data-detail-key="{{ $n }}" data-search-row id="gallery-{{ $n }}" data-offer-number="{{ $n }}">
    @foreach ($table->columns as $key => $col)
        @switch($key)
        @case('title')
    <td class="{{ $col->classes() }}">
        <x-cell.title :key="$n" :offer="$offer"><x-ui.links :offer="$offer"/></x-cell.title>
        <span class="cell-sub cell-sub--wrap" data-controller="fitline">
            <span class="fit-core sm:hidden"><x-vendor.ref :vendor-id="$offer->vendor_id" :ref="$offer->claim_ref"/></span>
            @if ($offer->gallery_from)<span class="nums sm:hidden">с {{ \App\Support\Ago::html($offer->gallery_from, true, words: false) }}</span>@endif
        </span>
    </td>
        @break
        @case('vendor')
    <td class="{{ $col->classes() }}"><x-vendor.ref :vendor-id="$offer->vendor_id" :ref="$offer->claim_ref" cell/></td>
        @break
        @case('city')
    <td class="{{ $col->classes() }}">@if ($offer->settlement)<x-ui.place class="whitespace-nowrap text-ink-muted">{{ $offer->settlement->name }}</x-ui.place>@endif</td>
        @break
        @case('from')
    <td class="{{ $col->classes() }}">{{ \App\Support\Ago::html($offer->gallery_from, time: true) }}</td>
        @break
        @case('left')
    <td class="{{ $col->classes() }}">
        @if ($live)<span class="nums {{ $offer->isGalleryEndingSoon() ? 'text-urgent' : 'text-accent-text' }}" data-controller="timer" data-timer-until-value="{{ $offer->gallery_until->toIso8601String() }}" data-timer-done-value="закрыта" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($offer->gallery_until, '') }}</span>
        @else<span class="nums text-ink-muted">{{ $gone }}</span>@endif
    </td>
        @break
        @case('interest')
    {{-- Лайк сверху, срок снизу — всегда на своих местах (05.12.2026, владелец: «дата скачет», «как на ютубе», «число слева»):
         число и палец, серый; я сам отметил — зелёный; нажатие — шторка «Интерес» страницы (`interest_like_controller`). --}}
    <td class="{{ $col->classes() }}">
        <button type="button" @class(['like', 'is-mine' => $offer->my_interest]) data-controller="emit" data-action="emit#send" data-emit-event-param="interest-like:open" data-emit-number-param="{{ $n }}" data-emit-offer-param="{{ $offer->id }}" aria-label="Интерес{{ $count ? ': '.$count : '' }}">@if ($count)<span class="nums">{{ $count }}</span>@endif<x-ui.icon name="thumbs-up" class="size-4"/></button>
        <span class="cell-sub sm:hidden nums">@if ($live)<span class="{{ $offer->isGalleryEndingSoon() ? '!text-urgent' : '' }}" data-controller="timer" data-timer-until-value="{{ $offer->gallery_until->toIso8601String() }}" data-timer-done-value="закрыта" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($offer->gallery_until, '') }}</span>@else{{ $gone }}@endif</span>
    </td>
        @break
        @case('last')
    <td class="{{ $col->classes() }}">{{ \App\Support\Ago::html($last, time: true) }}</td>
        @break
        @endswitch
    @endforeach
</tr>
