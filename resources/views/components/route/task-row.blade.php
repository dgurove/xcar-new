{{-- Строка дела в текущем шаге пути (10.11.2026, владелец про шаг «Забрать автомобиль»: «лютое месиво» — письмо, ДКП, счёт были
     каждый своим видом, оранжевым и зелёными ссылками): значок (у письма — логотип поставщика), фраза, «›» справа, весь ряд — кнопка. Срочность — точкой у
     значка, не цветом текста. `href` — ссылка, `emit` — адрес окна писем (кнопка `letters:open`), `static` — просто строка без «›»,
     иначе кнопка шторки вмещающего `data-controller="sheet"`. `avatar` — человек вместо значка (менеджер, водитель на странице). `danger` — точка красная (просрочено), `urgent` — рыжая.
     `count` — лаймовая капсула «+3» справа перед «›» (новое к показу менеджеру, 27.11.2026, вариант В2). --}}
@props(['icon' => null, 'vendor' => null, 'avatar' => null, 'href' => null, 'emit' => null, 'static' => false, 'urgent' => false, 'danger' => false, 'count' => null])
@php $tag = $static ? 'div' : ($href ? 'a' : 'button'); @endphp
<{{ $tag }} @if ($static) @elseif ($href) href="{{ $href }}" @elseif ($emit) type="button" data-controller="emit" data-action="emit#send" data-emit-event-param="letters:open" data-emit-url-param="{{ $emit }}" @else type="button" data-action="sheet#open" @endif {{ $attributes->class('step-task') }}>
    {{-- Значок — общий `x-ui.row-icon` (05.12.2026: был свой `.step-task-icon` того же вида с мелким значком). --}}
    {{-- Логотип поставщика — 24 без круга, вровень с кружками пунктов шага (11.12.2026, владелец: «зачем лого страховой такое огромное»). --}}
    <x-ui.row-icon @class(['!size-6 !bg-transparent' => $vendor && ! $avatar])>
        @if ($avatar)
            <x-ui.avatar :user="$avatar" :size="36"/>
        @elseif ($vendor)
            <x-vendor.logo :vendor="$vendor" class="!size-6"/>
        @else
            <x-ui.icon :name="$icon" class="size-5"/>
        @endif
        @if ($urgent || $danger)
            <span @class(['step-task-dot', 'step-task-dot--danger' => $danger])></span>
        @endif
    </x-ui.row-icon>
    {{-- sub — вторая строка приглушённо («Показать менеджеру?» под «Письмо от 16.11 10:26», 16.11.2026). --}}
    <span class="min-w-0 flex-1"><span class="block">{{ $slot }}</span>@isset($sub)<span class="step-task-sub">{{ $sub }}</span>@endisset</span>
    @if ($count)<span class="step-task-count nums">{{ $count }}</span>@endif
    @unless ($static)<x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-dim"/>@endunless
</{{ $tag }}>
