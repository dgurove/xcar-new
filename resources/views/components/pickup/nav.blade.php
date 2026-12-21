{{-- Строка навигации страниц человека со стороны, как в iOS: 44 в высоту, три колонки `44px | 1fr | 44px`, всё по центру по
     вертикали — «‹» слева (`back`), знак XCAR посередине, справа «2 из 4» (`trailing`). --}}
@props(['home' => true])
<div {{ $attributes->class(['pickup-nav']) }}>
    <span class="pickup-nav-start">{{ $back ?? '' }}</span>
    @if ($home)<a href="/" class="pickup-logo" aria-label="XCAR"><x-ui.logo class="h-7 w-auto"/></a>@else<span class="pickup-logo" aria-label="XCAR"><x-ui.logo class="h-7 w-auto"/></span>@endif
    <span class="pickup-nav-end">{{ $trailing ?? '' }}</span>
</div>
