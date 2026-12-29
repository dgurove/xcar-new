{{-- Наценка над закупочной — только в CRM (`Offers\Margin`, 14.10.2026): ниже закупочной — меткой «Ниже закупочной» красным, ровно
     по ней — «Без наценки»; насколько ниже — только подсказкой (20.12.2026, владелец: «„в минус …“ — нейрослоп», «„−138 402“ непонятно —
     какая разница, насколько ниже, ниже — это уже плохо»). Тонкая наценка — «+4 600» оранжевым.
     Менеджерам и покупателям закупочной не видно — вне CRM и не админу метка не рисуется. `below` — слова метки, когда сравнивают не с закупочной («Ниже «Отдаём за»»). --}}
@props(['m' => null, 'below' => 'Ниже закупочной'])
@if ($m && \App\Support\Surface::current() === \App\Support\Surface::Crm && auth()->user()?->canManageCrm())
@php
    $loss = $m['tone'] === 'loss';
    $text = $loss ? ($m['diff'] < 0 ? $below : 'Без наценки') : '+'.\App\Support\Money::nums($m['diff']);
    $hint = $loss ? ($m['diff'] < 0 ? 'На '.\App\Support\Money::rub(abs($m['diff'])).' '.mb_strtolower(mb_substr($below, 0, 1)).mb_substr($below, 1) : 'По закупочной') : 'Наценка меньше 5 %';
@endphp
<span {{ $attributes->class(['ml-1.5 shrink-0 whitespace-nowrap text-sm', 'nums' => ! $loss, $loss ? 'text-danger' : 'text-urgent']) }} title="{{ $hint }}">{{ $text }}</span>
@endif
