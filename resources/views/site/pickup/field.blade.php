{{-- Поле анкеты строкой плашки: подпись сверху, ввод без подложки, ошибка под ним. `rule` — проверка шага в
     `stepper_controller` (`word` — фамилия, имя, отчество, `phone`, `email`). Значение — из `old()`, `given` или пропуска. --}}
@php
    $value = old($name, $given ?? $pass?->{$name});
    if (in_array($name, ['phone', 'driver_phone'], true) && $value && ! old($name)) {
        $value = \App\Support\Phone::format($value);
    }
@endphp
<label class="form-row {{ $errors->has($name) ? 'is-invalid' : '' }}">
    <span class="form-row-label">{{ $label }}</span>
    <input name="{{ $name }}" type="{{ $type }}" autocomplete="{{ $auto }}" {!! $extra !!} class="form-row-input" placeholder="{{ $placeholder }}" value="{{ $value }}" data-rule="{{ $rule }}">
    <span class="form-row-error" @unless ($errors->has($name)) hidden @endunless>{{ $errors->first($name) }}</span>
</label>
