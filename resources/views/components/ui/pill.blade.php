{{-- Пилюля: состояние или ссылка. tone: open, urgent, closed, danger, accent, soft, plain. Выбор «один из N» — не пилюлей, а
     переключателем `x-ui.segments` + `x-ui.seg`. --}}
@props(['tone' => null, 'href' => null, 'lg' => false])
@php $class = 'pill'.($tone ? ' pill-'.$tone : '').($lg ? ' pill-lg' : ''); @endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $class]) }}>{{ $slot }}</a>
@else
    <span {{ $attributes->merge(['class' => $class]) }}>{{ $slot }}</span>
@endif
