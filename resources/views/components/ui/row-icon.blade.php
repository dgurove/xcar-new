{{-- Значок в начале строки — одна дверь на всё приложение (05.12.2026, владелец: «тысячи одинаковых дубликатов»). Круг 36
     (`size="s"` — 32): раздел, человек, действие. `tile` — плитка размера значка файла (`.file-icon`): ссылка (05.12.2026, владелец:
     «иконка ссылки не круглая»). tone: plain — серый (значки строк серые, 05.12.2026), accent — лаймовый (только действие: «+ Новая…»,
     «Написать»); open, urgent, danger, muted — деньги (оплачено, к оплате, просрочено, неважное). Слот — своё вместо значка (аватар,
     логотип поставщика, иконка типа ТС, точка срочности поверх). --}}
@props(['name' => null, 'tone' => null, 'size' => null, 'tile' => false])
@php $brand = in_array($name, ['sbp', 'sberpay', 'card'], true); @endphp
{{-- Способ оплаты — знаком бренда (`x-ui.pay-mark`, одним цветом), а не самодельной иконкой. --}}
<span {{ $attributes->class(['row-icon', 'row-icon-'.($tone ?: 'plain'), 'row-icon-s' => $size === 's', 'row-icon-tile' => $tile]) }}>@if ($slot->isNotEmpty()){{ $slot }}@elseif ($brand)<x-ui.pay-mark :name="$name" :class="$size === 's' ? 'h-[18px] w-auto' : 'h-5 w-auto'"/>@else<x-ui.icon :name="$name" :class="$size === 's' ? 'size-[18px]' : 'size-5'"/>@endif</span>
