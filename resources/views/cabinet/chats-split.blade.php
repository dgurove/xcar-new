{{-- Список чатов и открытый чат — кусок экрана раздела «Чаты» сайта (`cabinet.chats`); сетка — как у «Чатов» CRM. Открыт
     чат — список ленивым фреймом `chat-rows`: на телефоне колонка скрыта и не грузится, на ПК подъезжает сразу. --}}
    <div class="chat-split chat-split-crm mt-4 {{ $current ? 'has-current' : '' }}" data-controller="split" data-split-rows-value="{{ $base }}/rows">
        @if ($current)
            <turbo-frame id="chat-rows" class="chat-rows" loading="lazy" src="{{ $base }}{{ ($q ?? '') !== '' ? '?q='.urlencode($q) : '' }}" target="_top" refresh="morph"></turbo-frame>
        @else
            <div class="chat-rows" id="chat-rows">@include('cabinet.chats-list')</div>
        @endif
        @include('cabinet.chats-pane')
    </div>
