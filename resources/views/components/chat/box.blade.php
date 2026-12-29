{{-- Лента чата с полем ввода. Сообщения приезжают фрагментами по seq; вверху подгружаются старые.
     Чата может ещё не быть: тогда приветствие площадки статичное (покупателю, чей чат — с его
     менеджером, лента просто пуста), а первое сообщение уходит на open и заводит чат.
     screen — экран мессенджера во всю высоту (кабинет, CRM); readonly — только читать (сотрудник
     в чужом чате). Над полем — чип ответа или правки, ряд превью выбранных фото; меню пузыря —
     один popover на ленту. --}}
@props(['chat' => null, 'messages', 'user', 'tall' => false, 'screen' => false, 'open' => null, 'readonly' => false, 'firstUnread' => 0, 'more' => false, 'greet' => true])
@php
    // Гостю с перепиской («Контакты») чат приходит со сборкой сайта: в гостевой его нет.
    \App\Support\Bundle::current() === 'guest' && \App\Support\Bundle::use('site');
    $readonly = $readonly || ($chat && $user && ! $chat->canPost($user));
    // Менеджер в чате своей идущей сделки (10.12.2026, `x-chat.doc-ask`): фото и файлы — сначала «Это точно не реквизиты?».
    $askHref = ! $readonly && $chat && $user && $chat->user_id === $user->id && ! $chat->isCounterpart($user) && \App\Chats\Actions\FileToDeal::dealOf($chat)
        ? \App\Chats\Chat::carHref($chat->offer, $user) : null;
@endphp
<div data-controller="chat" data-chat-url-value="{{ $chat ? '/chats/'.$chat->id.'/messages' : '' }}" data-chat-open-value="{{ $open ?? '' }}" data-chat-id-value="{{ $chat?->id ?? 0 }}" data-chat-last-value="{{ $messages->max('seq') ?? 0 }}" data-chat-readonly-value="{{ $readonly ? 'true' : 'false' }}" data-action="live:chat@document->chat#live live:chat-edit@document->chat#edited live:chat-read@document->chat#read live:chat-typing@document->chat#typing chat:filed->chat#filed" {{ $attributes->merge(['class' => 'chat '.($screen ? 'chat-screen' : ($tall ? 'chat-tall' : ''))]) }}>
    <div class="chat-list" data-chat-target="list" data-action="scroll->chat#scrolled dragover->chat#over:prevent drop->chat#drop:prevent">
        @if ($chat)
            @include('chat.messages', ['chat' => $chat, 'messages' => $messages, 'user' => $user, 'firstUnread' => $firstUnread, 'more' => $more, 'readonly' => $readonly])
        @elseif ($greet && !$user?->isBuyer())
            <div class="msg is-system"><div class="msg-system">{{ \App\Chats\Actions\OpenChat::GREETING }}</div></div>
        @endif
    </div>
    @unless ($readonly)
        {{-- Чипа «С кнопками» над полем больше нет (03.12.2026, владелец: «юзлес»): вопрос с кнопками шага площадка шлёт сама
             (`StepAsk::post`), напоминание — «Напомнить менеджеру». --}}
        <x-chat.bar :draft="'chat:'.($chat?->id ?? request()->path())"/>
        @if ($askHref)<x-chat.doc-ask :href="$askHref"/>@endif
    @endunless
</div>
