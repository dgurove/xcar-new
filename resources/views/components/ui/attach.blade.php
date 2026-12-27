{{-- Кнопка «Приложить…» — одна на всё приложение (27.12.2026, владелец: «странно, что у кнопок типа „приложить документ“ разный дизайн,
     должна быть одна дверь»): скрепка и слова, что приложить, во всю ширину своего места, рост 36. `primary` — лаймовая, когда это главное
     дело, `foot` — низ шторки (50), `fit` — по словам. Поле выбора — слотом; строками «… — Приложить», «+» и своими классами её не
     рисуют (`blade-lint`). Документ сделки одним файлом — `x-ui.photo-pdf`, он ставит эту же кнопку. --}}
@props(['label', 'primary' => false, 'foot' => false, 'fit' => false, 'disabled' => false])
@php
    $look = $attributes->class(['btn relative gap-2', 'btn-s' => ! $foot, 'btn-accent' => $primary || $foot, 'btn-quiet' => ! $primary && ! $foot,
        $fit ? 'w-fit' : 'w-full', $disabled ? 'opacity-50' : 'cursor-pointer']);
@endphp
@if ($disabled)
    <button type="button" {{ $look }} disabled><x-ui.icon name="attach" class="size-4"/>{{ $label }}</button>
@else
    <label {{ $look }}><x-ui.icon name="attach" class="size-4"/>{{ $label }}{{ $slot }}</label>
@endif
