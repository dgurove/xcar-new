{{-- Сегмент из радиокнопок — одна дверь «один из N» радио (18.12.2026, владелец: «все такие слайдеры к единой двери, от лишнего кода
     избавиться»; капсула по гайдлайнам Apple, вид — `.segment` в `kit/buttons.css`, своих правил вида по месту нет).
     options — значение => надпись или массив `['label' => …, 'attrs' => [...], 'class' => …, 'disabled' => bool]`: атрибуты ложатся на
     `input` (`data-ask`, `data-selection`…), класс — на `label` (`vat-sug`). value — отмеченное. action — `data-action` каждого варианта,
     disabled — все варианты выключены. pick — переключает панели reveal (data-reveal-key), reveal — значение => data-reveal-label
     (надпись кнопки формы под выбранное). required — без выбора форма не уходит, ошибка словами `check-text` под сегментом
     (`formCheck`). size `s` — компактный (`segment-s`: в поповере, в строке рядом с текстом). fit — по содержимому, длинный листается
     вбок (`.segment-fit` в `.segment-row`, как `x-ui.segments`). --}}
@props(['name', 'options', 'value' => null, 'pick' => false, 'reveal' => [], 'required' => false, 'checkText' => null, 'action' => null,
    'disabled' => false, 'size' => null, 'fit' => false])
@php
    $actions = trim(($pick ? 'reveal#pick ' : '').($action ?? ''));
@endphp
@if ($fit)<div {{ $attributes->class(['segment-row']) }}>@endif
<div @if ($fit) class="segment segment-fit {{ $size === 's' ? 'segment-s' : '' }}" @else {{ $attributes->class(['segment', 'segment-s' => $size === 's']) }} @endif>
    @foreach ($options as $key => $option)
        @php
            $option = is_array($option) ? $option : ['label' => $option];
            $off = $disabled || ($option['disabled'] ?? false);
        @endphp
        <label @if (isset($option['class'])) class="{{ $option['class'] }}" @endif><input type="radio" name="{{ $name }}" value="{{ $key }}" @checked((string) $value === (string) $key) @disabled($off) @if ($required) required @if ($checkText) data-check-text="{{ $checkText }}" @endif @endif @if ($actions !== '') data-action="{{ $actions }}" @endif @isset($reveal[$key]) data-reveal-label="{{ $reveal[$key] }}" @endisset {{ new \Illuminate\View\ComponentAttributeBag($option['attrs'] ?? []) }}><span>{{ $option['label'] }}</span></label>
    @endforeach
</div>
@if ($fit)</div>@endif
