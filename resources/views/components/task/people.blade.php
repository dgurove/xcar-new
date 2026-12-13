{{-- Кому — галками (13.12.2026, «Передать…», «Поручить»): несколько человек — «кто первый сделает, тот и молодец». Отмеченное — `value`. --}}
@props(['staff', 'value' => [], 'name' => 'users'])
<div class="list">
    @foreach ($staff as $u)
        <label class="row row-check">
            <x-ui.avatar :user="$u" :size="32"/>
            <span class="min-w-0 flex-1 truncate">{{ $u->name }}</span>
            <span class="check"><input type="checkbox" name="{{ $name }}[]" value="{{ $u->id }}" @checked(in_array($u->id, (array) $value))></span>
        </label>
    @endforeach
</div>
@error($name)<p class="field-error mt-1 text-sm text-danger">{{ $message }}</p>@enderror
