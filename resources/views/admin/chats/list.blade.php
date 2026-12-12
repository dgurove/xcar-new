{{-- Колонка строк «Чатов» CRM: лупа и строки (страница списка и ленивый фрейм `chat-rows` открытого чата). --}}
<x-chat.list-head search="Имя, телефон, ТС, номер" :url="$base" :count="$chats->total()" :q="$q" :people="\App\Chats\Direct::partners($me)->isNotEmpty()"/>
<div class="chat-rows-body" id="chat-rows-body">
    @if ($chats->isEmpty() && $people->isEmpty())
        <x-ui.empty>{{ $q !== '' ? 'Ничего не нашли' : 'Чатов нет' }}</x-ui.empty>
    @else
        <div class="chat-rows-list" data-fresh-on-back data-more="{{ $chats->hasMorePages() ? 1 : 0 }}">
            <x-chat.people :people="$people" :me="$me" :base="$base" :qs="$qs" :current="$current" staff/>
            @foreach ($chats as $c)
                <x-chat.row :chat="$c" :me="$me" :href="$base.'/'.$c->id.$qs" :current="$c->id === $current" staff/>
            @endforeach
        </div>
        <x-ui.pager :of="$chats"/>
    @endif
</div>
