{{-- Шапка-контакт: кружок слева, имя и чипы фактов рядом, ряд круглых действий с подписью
     (слот acts) — на телефоне своей строкой под именем (рядом с тремя чипами имя сжималось до
     «Мене…», а подписи действий наезжали на чипы), от sm — справа одной строкой; sidebar — в
     правой колонке от lg столбиком в карточке. user — аватар, без него — кружок с иконкой (группа). --}}
@props(['name', 'user' => null, 'icon' => 'people', 'sidebar' => false])
@php $col = $sidebar ? ' lg:flex-col lg:items-center lg:text-center lg:rounded-(--radius-xl) lg:bg-surface lg:p-6' : ''; $center = $sidebar ? ' lg:justify-center' : ''; @endphp
{{-- В узкой карточке справа четыре действия (позвонить, написать, изменить, войти как) влезают одной строкой только с шагом 8. --}}
<div {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-x-4 gap-y-3'.$col]) }}>
    @if ($user)
        <x-ui.avatar :user="$user" :size="56" class="text-xl sm:!size-16 sm:!text-2xl"/>
    @else
        <span class="flex size-14 shrink-0 items-center justify-center rounded-full bg-surface-3 text-ink sm:size-16"><x-ui.icon :name="$icon" class="size-7"/></span>
    @endif
    {{-- В карточке справа имя во всю её ширину и по центру; длинное — в две строки поровну, а не за край. --}}
    <div class="min-w-0 flex-1{{ $sidebar ? ' lg:w-full' : '' }}">
        <h1 class="truncate text-xl leading-tight sm:text-2xl{{ $sidebar ? ' lg:whitespace-normal lg:text-balance' : '' }}">{{ $name }}</h1>
        @if (isset($chips) && !$chips->isEmpty())<div class="mt-1.5 flex flex-wrap gap-1.5{{ $center }}">{{ $chips }}</div>@endif
    </div>
    @if (isset($acts) && !$acts->isEmpty())<div class="acts w-full shrink-0 sm:w-auto{{ $center }}{{ $sidebar ? ' lg:gap-x-2' : '' }}">{{ $acts }}</div>@endif
</div>
