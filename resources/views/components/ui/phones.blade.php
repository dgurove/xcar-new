{{-- Телефоны чипами — одна дверь ввода номера (02.12.2026, владелец: «как адресаты почты чипами», «везде к единому модулю»;
     `phones_controller`). Рисует его `x-ui.field` сам у любого поля телефона (по имени, как даты — `x-ui.date`); руками — только
     вне `x-ui.field`. В форму — скрытое `name`: номера через запятую видом «+7 916 123-45-67» (сервер — `Phone::normalize`
     одному, `Phone::list` нескольким). max — сколько номеров: 1 (логин, адрес вывоза) или больше (`many` у поля). Атрибуты
     (`form`, `data-action`, `data-*-target` чужих контроллеров) — на скрытом поле: его значение и события читают они. --}}
@props(['name', 'id' => null, 'value' => null, 'max' => 1, 'placeholder' => null, 'required' => false])
@php
    $id ??= 'ph-'.str_replace(['[', ']'], ['-', ''], $name);
    $list = \App\Support\Phone::list($value);
    $shown = implode(', ', array_map(fn ($p) => \App\Support\Phone::show($p), $list));
    $actions = trim('change->phones#load '.$attributes->get('data-action'));
@endphp
<div class="field-input phones{{ $list ? ' has-phones' : '' }}" data-controller="phones" data-phones-max-value="{{ max(1, (int) $max) }}" data-action="click->phones#focus">
    <input type="hidden" name="{{ $name }}" value="{{ $shown }}" data-phones-target="value" data-action="{{ $actions }}" @if ($required) data-required @endif
        {{ $attributes->except(['data-action', 'class', 'id', 'type', 'inputmode', 'autocomplete']) }}>
    <span class="phones-list" data-phones-target="list">@foreach ($list as $p)<span class="phone-chip{{ \App\Support\Phone::sane($p) ? '' : ' is-bad' }}"><button type="button" class="phone-chip-label nums">{{ \App\Support\Phone::show($p) }}</button><button type="button" class="phone-chip-x" aria-label="Убрать"><x-ui.icon name="remove" class="size-3.5"/></button></span>@endforeach</span>
    <input id="{{ $id }}" type="tel" inputmode="tel" autocomplete="{{ $attributes->get('autocomplete', 'tel') }}" enterkeyhint="next" class="phones-input"
        @if ($list && count($list) >= max(1, (int) $max)) hidden @endif
        placeholder="{{ $list ? ' ' : $placeholder }}" data-placeholder="{{ $placeholder }}" data-phones-target="input"
        data-action="input->phones#typed keydown->phones#key paste->phones#paste blur->phones#blur" @disabled($attributes->get('disabled'))>
</div>
<p class="field-error" data-phones-error hidden></p>
