{{-- Срок закупки словом: идёт приём — до даты или обратный отсчёт (меньше суток — оранжевым), иначе «Приём закрыт». --}}
@props(['purchase'])
@if ($purchase->acceptsOffers() && $purchase->offers_close_at)
    <x-ui.state :tone="$purchase->offers_close_at->diffInHours(now(), true) < 24 ? 'urgent' : 'accent'" {{ $attributes }}>
        @if ($purchase->offers_close_at->isAfter(now()->addDay()))до {{ \App\Support\Ago::html($purchase->offers_close_at, true, words: false) }} МСК
        @else осталось&nbsp;<span class="nums" data-controller="timer" data-timer-until-value="{{ $purchase->offers_close_at->toIso8601String() }}" data-timer-done-value="0:00" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($purchase->offers_close_at, '') }}</span>@endif
    </x-ui.state>
@elseif ($purchase->acceptsOffers())
    <x-ui.state tone="accent" {{ $attributes }}>приём цен</x-ui.state>
@else
    {{-- Пробел — внутри вывода: перед `{{ }}` в @if Blade его съедал («приём закрыт18.09»). --}}
    <x-ui.state tone="closed" {{ $attributes }}>приём закрыт{!! $purchase->offers_close_at ? ' '.\App\Support\Ago::html($purchase->offers_close_at, words: false) : '' !!}</x-ui.state>
@endif
