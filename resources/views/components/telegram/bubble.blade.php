{{-- Сообщение основного бота в чате: то же, что придёт в Telegram (Telegram\Preview).
     Строка с VIN — HtmlString (<code>), {{ }} выводит её как есть, остальное экранирует. --}}
@props(['message'])
<x-telegram.chat :key="$message['button']" data-telegram-target="scene">
    <b>{{ $message['title'] }}</b>
    @foreach ($message['lines'] as $line)<br>{{ $line }}@endforeach
</x-telegram.chat>
