{{-- Да / нет / неизвестно — тем же переключателем `x-ui.segment`. --}}
@props(['name', 'label', 'value' => null, 'span' => null])
@php $v = old($name, $value === null ? '' : ($value ? '1' : '0')); @endphp
<div class="field {{ $span }}">
    <span class="field-label">{{ $label }}</span>
    <x-ui.segment :name="$name" :options="['1' => 'Да', '0' => 'Нет', '' => '—']" :value="$v"/>
</div>
