{{-- Шапка шага сделки у менеджера одной строкой (18.11.2026, владелец): слева значок — наш ход серыми часами, его — «!» в жёлтом
     круге того же размера; заголовок слева по середине; справа по середине время — у его хода сколько осталось (вышло — «−3ч»
     красным), у нашего — сколько идёт. Описаний под ней нет. Чей ход и слова — `Offers\Turn`.
     Дело ниже на странице (`Turn::$target`, 11.12.2026: «Указать покупателя» — к блоку покупателя) — вся шапка ссылкой со «›» справа. --}}
@props(['turn'])
@php $tag = $turn->target ? 'a' : 'div'; @endphp
<{{ $tag }} @if ($turn->target) href="{{ $turn->target }}" data-turbo="false" @endif {{ $attributes->class('flex items-center gap-3') }}>
    @if ($turn->mine)
        {{-- «!» прорезан в жёлтом круге насквозь, а не чёрным поверх (11.12.2026, владелец: «не чёрный, а прозрачный и красивее»). --}}
        <svg class="size-6 shrink-0" viewBox="0 0 24 24" aria-hidden="true"><path style="fill: var(--color-yellow)" fill-rule="evenodd" d="M12 2a10 10 0 1 0 0 20a10 10 0 1 0 0-20ZM12 6.1c.7 0 1.25.56 1.25 1.25v5.6a1.25 1.25 0 0 1-2.5 0v-5.6c0-.69.56-1.25 1.25-1.25ZM12 15.45a1.5 1.5 0 1 1 0 3a1.5 1.5 0 1 1 0-3Z"/></svg>
    @else
        <x-ui.icon name="clock" class="size-6 shrink-0 text-ink-dim"/>
    @endif
    <h2 class="min-w-0 flex-1 text-base">{{ $turn->title }}</h2>
    @if ($turn->mine && $turn->until)
        <span @class(['nums shrink-0 whitespace-nowrap text-ink-muted', '!text-danger' => $turn->until->isPast()]) data-controller="timer" data-timer-until-value="{{ $turn->until->toIso8601String() }}" data-timer-done-value="-" data-timer-coarse-value="true" data-timer-word-value="">{{ $turn->until->isPast() ? '−'.\App\Support\Ago::since($turn->until) : \App\Support\Ago::left($turn->until, '') }}</span>
    @elseif (! $turn->mine && $turn->since)
        <span class="nums shrink-0 whitespace-nowrap text-ink-muted" data-controller="timer" data-timer-since-value="{{ $turn->since->toIso8601String() }}" data-timer-coarse-value="true">{{ \App\Support\Ago::since($turn->since) }}</span>
    @endif
    @if ($turn->target)<x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-dim"/>@endif
</{{ $tag }}>
