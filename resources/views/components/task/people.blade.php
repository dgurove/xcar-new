{{-- Кто делает — один человек (27.12.2026, владелец: «один ответственный»; до того галками — «кто первый сделает», и задачи на двоих
     висели). Отмеченный — первый живой из `value`; `none` — подпись строки «никто отдельно» (раскладка и этап, где человек не обязателен). --}}
@props(['staff', 'value' => [], 'name' => 'users', 'none' => null])
@php $picked = collect((array) $value)->map(fn ($id) => (int) $id)->first(fn ($id) => $staff->contains('id', $id)); @endphp
<div class="list">
    @foreach ($staff as $u)
        <label class="row row-check">
            <x-ui.avatar :user="$u" :size="32"/>
            <span class="min-w-0 flex-1 truncate">{{ $u->name }}</span>
            <span class="check"><input type="radio" name="{{ $name }}[]" value="{{ $u->id }}" @checked($u->id === $picked)></span>
        </label>
    @endforeach
    @if ($none)
        <label class="row row-check">
            <span class="min-w-0 flex-1 truncate">{{ $none }}</span>
            <span class="check"><input type="radio" name="{{ $name }}[]" value="" @checked($picked === null)></span>
        </label>
    @endif
</div>
@error($name)<p class="field-error mt-1 text-sm text-danger">{{ $message }}</p>@enderror
