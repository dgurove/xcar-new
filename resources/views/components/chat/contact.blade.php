{{-- Шторка-контакт из шапки чата: крупный аватар, имя, статус, телефон номером («Позвонить» снята 10.11.2026),
     ниже — остальные чаты с этим человеком. Площадка (user пуст) — знак приложения, без звонка. --}}
@props(['user' => null, 'name', 'status' => null, 'chats' => null, 'me'])
<x-ui.sheet id="chat-contact">
    <div class="-mt-8 flex flex-col items-center text-center">
        <x-chat.avatar :user="$user" :size="72" :online="$status === 'в сети'" class="text-2xl"/>
        <div class="mt-3 text-lg font-semibold">{{ $name }}</div>
        @if ($status)<div class="text-sm text-ink-muted">{{ $status }}</div>@endif
        {{-- Телефон сотрудника менеджеру не показываем (личка, 22.11.2026): только имя и «в сети». --}}
        @if ($user?->phone && ! ($user->canEditDeals() && ! $me?->canEditDeals()))
            <div class="mt-3">
                <x-ui.phone :user="$user"/>
            </div>
        @endif
    </div>
    @if ($chats?->isNotEmpty())
        <h3 class="list-head mt-3">Ещё чаты</h3>
        <div class="list">
            @foreach ($chats as $c)
                <a href="{{ \App\Chats\Chat::path($c->id) }}" class="row" data-turbo-action="replace">
                    <div class="min-w-0 flex-1">
                        <div class="flex items-baseline gap-2"><span class="truncate {{ $c->unread_for_user ? 'font-semibold' : '' }}">{{ $c->offer?->titleWithYear() ?? \App\Chats\Chat::PLATFORM }}</span><span class="ml-auto shrink-0 text-sm text-ink-muted">{{ \App\Support\Ago::html($c->last_message_at, short: true) }}</span></div>
                        <div class="truncate text-sm {{ $c->unread_for_user ? '' : 'text-ink-muted' }}">{{ $c->lastPreview($me) }}</div>
                    </div>
                    @if ($c->unread_for_user)<span class="badge">{{ $c->unread_for_user }}</span>@endif
                </a>
            @endforeach
        </div>
    @endif
</x-ui.sheet>
