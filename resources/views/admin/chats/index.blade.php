{{-- Чаты в CRM: панель «список | переписка», лупа — над строками (x-chat.list-head), пилюль нет. Чат площадки — с
     полем ответа; переписка покупателя с менеджером (открывают из карточки пользователя) — только читается (readonly:
     поля нет, счётчики не трогаются), в баре — покупатель и чип его менеджера. --}}
@php
    $current ??= null;
    $chat ??= null;
    $with ??= null;
    $people ??= collect();
    $me = auth()->user();
    // Своя личка (22.11.2026, `Chats\Direct`) — собеседник читающего, с полем ответа; чужая переписка — участник и чип второй стороны.
    $party = $chat?->hasParty($me) && $chat->manager_id;
    $other = $chat ? ($party ? $chat->otherFor($me) : $chat->user) : $with;
    $name = $chat ? ($party ? $chat->counterpartName($me) : $chat->displayName()) : $with?->name;
    $qs = request()->getQueryString() ? '?'.request()->getQueryString() : '';
    // Тот же экран и в XCAR Chat (20.11.2026): там корень — `/chats`, а карточки людей CRM нет.
    $base = \App\Chats\Chat::base();
    $crm = \App\Support\Surface::inCrm();
    // Кусок экрана (`Chats\ChatFrame`): `screen` — только фрейм переписки, `rows` — только строки для ленивого фрейма списка.
    $frame ??= null;
@endphp
@if ($frame === 'rows')
    <turbo-frame id="chat-rows" target="_top">@include('admin.chats.list')</turbo-frame>
@elseif ($frame === 'screen')
    @include('chat.frame', ['title' => $name ?? 'Чаты', 'pane' => 'admin.chats.pane'])
@else
<x-ui.shell :title="$name ?? 'Чаты'" :heading="false" :back="$current ? ['Чаты', $base.$qs] : null" :back-row="false">
    <x-chat.list-top/>
    <div class="chat-split chat-split-crm mt-4 {{ $current ? 'has-current' : '' }}" data-controller="split" data-split-rows-value="{{ $base }}/rows">
        {{-- Открыт чат — список ленивым фреймом: на телефоне колонка скрыта и не грузится, на ПК подъезжает сразу. --}}
        @if ($current)
            <turbo-frame id="chat-rows" class="chat-rows" loading="lazy" src="{{ $base.$qs }}" target="_top" refresh="morph"></turbo-frame>
        @else
            <div class="chat-rows" id="chat-rows">@include('admin.chats.list')</div>
        @endif
        @include('admin.chats.pane')
    </div>
</x-ui.shell>
@endif
