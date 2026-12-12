{{-- Строки списка чатов по номерам (`GET {base}/rows?ids=`): живое обновление ставит каждую на место по `data-order`
     (`split_controller`). Тот же `x-chat.row`, что в списке; адрес — без поиска: при открытом поиске строки не трогаются. --}}
@foreach ($chats as $c)
    <x-chat.row :chat="$c" :me="$me" :href="$base.'/'.$c->id" :staff="$staff"/>
@endforeach
