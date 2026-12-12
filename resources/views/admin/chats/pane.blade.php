{{-- Переписка «Чатов» CRM — фрейм `chat-screen`: на странице справа от списка и одна в ответе фреймом (`chat/frame`). --}}
<turbo-frame id="chat-screen" class="chat-pane" target="_top">
    @if ($chat)
        <x-chat.screen :chat="$chat" :messages="$messages" :user="$user" :name="$name" :other="$other" :back="$base.$qs" :first-unread="$firstUnread" :more="$more" :readonly="! $chat->canPost($user)" :link="$crm && $other && $user->canManageCrm() ? '/settings/users/'.$other->id.'?chat='.$chat->id : null"/>
    @elseif ($with)
        {{-- Пустая личка: первое сообщение её заведёт (`POST /chats/with/{user}`), приветствия площадки нет. --}}
        <x-chat.screen :chat="null" :messages="$messages" :user="$user" :name="$name" :other="$with" :back="$base.$qs" :open="'/chats/with/'.$with->id" :greet="false"/>
    @else
        <x-chat.empty/>
    @endif
</turbo-frame>
