{{-- Экран чата: шапка с собеседником, плашка ТС, лента и поле. Аватар и имя в шапке ведут к человеку:
     link — страница (менеджеру покупатель, сотруднику карточка в CRM), sheet — шторка-контакт
     (покупателю менеджер или площадка); status — подпись под именем вместо реального seen_at. --}}
@props(['chat', 'messages', 'user', 'name', 'other' => null, 'offer' => null, 'back' => \App\Chats\Chat::ROOT, 'open' => null, 'firstUnread' => 0, 'more' => false, 'readonly' => false, 'link' => null, 'sheet' => false, 'status' => false, 'chats' => null, 'greet' => true])
@php
    $offer ??= $chat?->offer;
    // Машина ушла от человека (круг сузили, сделка, снята) — переписка остаётся, а цены и перехода к машине нет; в его архиве
    // (`Offer::isArchivedFor`, 30 дней) — плашка ведёт на архивную страницу.
    $carOpen = $offer && ($readonly || $offer->isVisibleTo($user) || $offer->isArchivedFor($user));
    $price = $carOpen ? \App\Offers\PriceView::for($offer, $user) : null;
    $seen = $status === false ? $other?->seenLabel() : $status;
    // Вид сотрудника — в CRM и у сотрудника в XCAR Chat (`Chat::staffView`); карточка человека и меню — только в CRM.
    $crm = \App\Chats\Chat::staffView($user);
    $inCrm = \App\Support\Surface::inCrm();
    // Экран чата — экран приложения без шапки и таб-бара на телефоне: `body.chat-open` (x-ui.layout).
    request()->attributes->set('chat-page', true);
    // Машина капсулой под шапкой — лента уходит под обе (`body.chat-with-car`: верх ленты ниже на высоту капсулы, 16.12.2026).
    if ($offer) request()->attributes->set('chat-car', true);
@endphp
<div class="chat-page">
    <div class="chat-head" @if ($sheet) data-controller="sheet" @endif>
        <x-chat.back :href="$back"/>
        @if ($link)<a href="{{ $link }}" class="chat-who" data-turbo-action="advance">@elseif ($sheet)<button type="button" class="chat-who" data-action="sheet#open">@else<div class="chat-who">@endif
            <x-chat.avatar :user="$other" :size="36" :online="$seen === 'в сети'"/>
            <div class="min-w-0 flex-1">
                <div class="chat-who-name truncate">{{ $name }}</div>
                {{-- Гость «Написать нам» — почта, куда уйдёт ответ сотрудника (`SendGuestReply`), нажатие её копирует. --}}
                @if ($crm && $chat && ! $chat->user_id && $chat->guest_email)<div class="chat-who-sub truncate"><x-mail.address :email="$chat->guest_email"/></div>
                @else<div class="chat-who-sub truncate" data-chat-status>{{ $seen }}</div>@endif
            </div>
        @if ($link)</a>@elseif ($sheet)</button>@else</div>@endif
        {{-- Машина — в шапке (16.12.2026, владелец: «как закреп в Telegram, в строку с именем»): на ПК капсулой в ряд между собеседником
             и «⋯», на телефоне — своей строкой под ним (перенос ряда). --}}
        @if ($offer)
            @if ($carOpen)<a href="{{ \App\Chats\Chat::carHref($offer, $user) }}" class="chat-car" target="_top" {!! \App\Chats\Chat::sheetAttrs($offer) !!}>@else<div class="chat-car">@endif
                <div class="chat-car-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="40px"/></div>
                <span class="min-w-0 flex-1 truncate text-sm">{{ $offer->titleWithYear() }}</span>
                @if ($price?->shown())<span class="nums shrink-0 text-sm text-ink-muted">{{ $price::money($price->to) }} ₽</span>@endif
                @if ($carOpen)<x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>@endif
            @if ($carOpen)</a>@else</div>@endif
        @endif
        @if ($readonly && $chat?->manager)
            @if ($inCrm && $user?->canManageCrm())<a href="/settings/users/{{ $chat->manager_id }}?chat={{ $chat->id }}" class="chip person shrink-0"><x-ui.avatar :user="$chat->manager" :size="20"/>{{ $chat->manager->shortName() }}</a>@else<x-ui.person :user="$chat->manager" class="shrink-0"/>@endif
        @endif
        @if ($crm && ! $readonly && $chat?->exists && ! $chat->manager_id && $user?->isAdmin())
            {{-- Спам и реклама — удалить чат целиком (06.10.2026). --}}
            <x-ui.more :id="'chat-more-'.$chat->id" class="shrink-0">
                <div class="menu-group">
                    <form method="post" action="{{ \App\Chats\Chat::base() }}/{{ $chat->id }}" data-turbo-frame="_top" data-turbo-confirm="Удалить чат целиком? Вернуть его нельзя" data-turbo-confirm-label="Удалить">@csrf @method('delete')<button class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="delete" class="size-5"/>Удалить чат</button></form>
                
                </div>
            </x-ui.more>
        @endif
        @if ($sheet)<x-chat.contact :user="$other" :name="$name" :status="$seen" :chats="$chats" :me="$user"/>@endif
    </div>
    <x-chat.box :chat="$chat" :messages="$messages" :user="$user" :first-unread="$firstUnread" :more="$more" :readonly="$readonly" :open="$open ?? ($chat || !$offer ? null : '/offers/'.$offer->number.'/chat')" :greet="$greet" screen/>
</div>
