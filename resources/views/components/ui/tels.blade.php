{{-- Несколько телефонов строкой (02.12.2026, `x-ui.phones`): каждый — своим `x-ui.tel` («Скопировать / Позвонить»), через запятую;
     не влезли — переносятся, номер целиком. value — список или строка через запятую (`Phone::list`). --}}
@props(['value'])
@php $list = \App\Support\Phone::list($value); @endphp
@if ($list)<span {{ $attributes->merge(['class' => 'tels']) }}>@foreach ($list as $p)<x-ui.tel :value="$p"/>@if (! $loop->last)<span class="text-ink-muted">, </span>@endif{{ "" }}@endforeach</span>@endif
