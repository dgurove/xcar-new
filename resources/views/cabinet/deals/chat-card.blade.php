{{-- Чат по сделке — карточкой над «Расчётом», как диалог в списке мессенджера (06.10.2026, владелец: «кнопка чата — в
     блоке над продажей, и писать там, если новое сообщение»): знак XCAR с пузырём, «Чат с XCAR», время, последнее сообщение,
     у непрочитанного — счётчик. Переписки ещё нет — «Написать сообщение». Новое сообщение
     перечитывает карточку само (`reload` по `live:chat`). --}}
@php
    $chat = \App\Chats\Chat::withLast()->where('offer_id', $offer->id)->where('user_id', auth()->id())->whereNull('manager_id')->first();
    $chat = $chat?->last_message_at ? $chat : null;
    $unread = (int) ($chat?->unread_for_user ?? 0);
@endphp
<turbo-frame id="deal-chat" data-controller="reload" data-reload-url-value="/deals/{{ $deal->id }}/chat" data-action="live:chat@document->reload#load">
    {{-- Что это чат — видно сразу (владелец: «непонятно, что это чат» при голом знаке и «Администрация XCAR»): пузырь
         в углу знака, «Чат с XCAR», под ним последнее сообщение или «Написать сообщение». --}}
    <a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" target="_top" class="box deal-chat">
        <x-chat.card-body :chat="$chat" title="Чат с XCAR" :unread="$unread"/>
    </a>
</turbo-frame>
