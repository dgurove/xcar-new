{{-- Переписка «Чатов» сайта — фрейм `chat-screen`: на странице справа от списка и одна в ответе фреймом (`chat/frame`). --}}
<turbo-frame id="chat-screen" class="chat-pane" target="_top">
    @if ($current)
        <x-chat.screen :back="$base" :chat="$chat" :offer="$offer" :messages="$messages" :user="$me" :name="$name" :other="$other" :open="match ($current) { 'support' => '/chats/support', 'with' => '/chats/with/'.$with->id, default => null }" :greet="$current !== 'with'" :first-unread="$firstUnread" :more="$more" :link="$link" :sheet="! $mine" :status="$status" :chats="$others"/>
    @else
        <x-chat.empty/>
    @endif
</turbo-frame>
