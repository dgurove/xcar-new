{{-- Вариант переключателя `x-ui.segments`: ссылка, выбранный — `current` (aria-current). Число — `<span class="nums">` в слоте. --}}
@props(['href', 'current' => false])
<a href="{{ $href }}" {{ $attributes }} @if ($current) aria-current="true" @endif>{{ $slot }}</a>
