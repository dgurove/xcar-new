{{-- Плашка машины — одна дверь (18.12.2026, владелец: «фотка у сделки выглядит как аватарка пользователя из-за того, что круглая»,
     «все плашки сделок к единой двери»; по закреплённому сообщению Telegram): капсула, слева черта, фото квадратом со скруглением
     (круг — только у людей), сверху где машина полужирным («Сделка»), под ним название с годом, «›» (владелец: «писал бы не название и
     серым „Сделка“, а „Сделка“ полужирным чёрным, под ним название»; как «Закреплённое сообщение» над текстом в Telegram). Где: шапка чата (`x-chat.screen`, класс места
     `chat-car`), над письмами (`x-mail.case-head`, `case-car`), у письма своей машины (`x-mail.letter`, compact). Вид — `@utility
     car-pill` и `.car-pill-*` в `kit/car.css`; своих фото, текста и «›» местам не писать.
     - href пуст — `div` (машина без перехода); attrs — готовая строка атрибутов (шторка сделки, `data-turbo="false"`).
     - sub — верхняя строка (где машина); end — серым концом строки названия (цена в чате); endNote — НДС за ней, на телефоне нет: название важнее.
     - Слот — кнопки после текста («Привязать», «Завести» у «ТС не привязано»); тогда «›» нет. --}}
@props(['href' => null, 'attrs' => '', 'media' => null, 'cat' => null, 'name' => '', 'sub' => null, 'end' => null, 'endNote' => null, 'compact' => false, 'muted' => false])
@php
    $tag = $href ? 'a' : 'div';
    $cat = $cat instanceof \App\Cars\Category ? $cat->icon() : ($cat ?: 'cat-car');
    $acts = trim((string) $slot) !== '';
@endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @endif {{ $attributes->class(['car-pill-door', 'car-pill--compact' => $compact]) }} {!! $attrs !!}>
    <span class="car-pill-bar" aria-hidden="true"></span>
    <span class="car-pill-photo"><x-offer.photo :media="$media" :cat="$cat" :sizes="$compact ? '32px' : '40px'"/></span>
    <span class="car-pill-text">
        @if ($sub && ! $compact)<span class="car-pill-sub">{{ $sub }}</span>@endif
        <span class="car-pill-line"><span @class(['car-pill-name', 'text-ink-muted' => $muted])>{{ $name }}</span>@if ($end)<span class="car-pill-end nums">{{ $end }}@if ($endNote)<span class="max-sm:hidden"> {{ $endNote }}</span>@endif</span>@endif</span>
    </span>
    @if ($acts){{ $slot }}@elseif ($href)<x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>@endif
</{{ $tag }}>
