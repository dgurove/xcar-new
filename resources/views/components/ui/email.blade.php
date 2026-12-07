{{-- Адрес почты — одна дверь, как `x-ui.tel` (07.12.2026, владелец: «по нажатию на почту не почтовый клиент, а окошко: скопировать
     или написать», везде): лаймовым текстом, нажатие — окошко `tel.js` («Скопировать» главная, «Написать»). text — свой вид. --}}
@props(['value', 'text' => null])
@php $address = trim((string) $value); @endphp
@if ($address !== '')<a href="mailto:{{ $address }}" {{ $attributes->merge(['class' => 'mail break-all text-accent-text']) }}>{{ $text ?? $address }}</a>@endif
