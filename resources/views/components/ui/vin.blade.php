{{-- Поле VIN с ✨: кнопка загорается на семнадцатом знаке, по клику декодер
     заполняет пустые поля формы. Форма несёт data-controller="vin". --}}
@props(['name' => 'vin', 'label' => 'VIN', 'value' => null, 'afterLabel' => null, 'span' => null, 'required' => false])
@php
    $id = 'f-'.$name;
    $error = $errors->first($name);
    $bound = old($name, $value);
@endphp
<div class="field vin {{ $span }} {{ $error ? 'field-invalid' : '' }}">
    @if ($afterLabel)<span class="field-label flex items-center gap-1.5"><label for="{{ $id }}">{{ $label }}@if ($required)<x-ui.req/>@endif</label>{{ $afterLabel }}</span>
    @else<label for="{{ $id }}" class="field-label">{{ $label }}@if ($required)<x-ui.req/>@endif</label>@endif
    <div class="vin-box">
        <input id="{{ $id }}" name="{{ $name }}" type="text" value="{{ $bound }}" maxlength="17" autocapitalize="characters" autocomplete="off" autocorrect="off" spellcheck="false"
            data-vin-target="input" data-action="input->vin#check keydown.enter->vin#enter"
            {{ $attributes->except('id')->merge(['class' => 'field-input uppercase']) }}>
        <button type="button" class="vin-magic" data-vin-target="button" data-action="vin#fill" aria-label="Заполнить по VIN" title="Заполнить по VIN" disabled>
            <x-ui.spark/>
        </button>
    </div>
    {{-- Слот after — строка сразу под полем (тумблер «Показывать на сайте», `x-ui.eye-check`). --}}
    {{ $after ?? '' }}
    {{ $hint ?? '' }}
    @if ($error)<p class="field-error">{{ $error }}</p>@endif
</div>
