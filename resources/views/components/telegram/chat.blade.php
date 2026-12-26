{{-- Чат с ботом, как в Telegram на iPhone (26.12.2026, владелец: «идея со скрином нравится, перерисуй нормально»): шапка стеклом, фон
     Telegram с рисунком, одно сообщение без аватара (в личке его нет), под ним кнопка. При открытии шторки бот «печатает» в шапке, потом
     приходит сообщение (`.is-playing`). Слот — содержимое пузыря, key — подпись кнопки. Только картинка (aria-hidden). --}}
@props(['name' => 'XCAR', 'key' => null, 'doing' => 'печатает'])
<div {{ $attributes->merge(['class' => 'tg-chat']) }} aria-hidden="true">
    <div class="tg-chat-bar">
        <span class="tg-chat-glass tg-chat-back"><x-ui.icon name="back" class="size-5"/></span>
        <span class="tg-chat-glass tg-chat-name">
            <span>{{ $name }}</span>
            <span class="tg-chat-state"><span>бот</span><span>{{ $doing }}</span></span>
        </span>
        <img src="/pwa/site/icon-maskable-512.png" alt="" class="tg-chat-face">
    </div>
    <div class="tg-message">
        <div @class(['tg-bubble', 'has-key' => $key])>{{ $slot }}<span class="tg-bubble-meta nums">{{ now()->format('H:i') }}</span></div>
        @if ($key)<div class="tg-key">{{ $key }}<x-ui.icon name="out" bold class="size-2.5"/></div>@endif
    </div>
</div>
