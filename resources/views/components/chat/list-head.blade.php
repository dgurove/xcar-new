{{-- Шапка колонки чатов: поле поиска над строками, открытое во всю ширину колонки (06.10.2026, владелец: «нет смысла
     сворачивать») — в CRM, у бота, у менеджера и покупателя.
     Живой поиск подменяет только строки (#chat-rows-body), поле остаётся. Строк пять и меньше — искать нечего, лупы нет;
     поиск уже идёт (q в адресе) — она есть. --}}
@props(['search', 'url', 'count', 'q' => '', 'people' => false])
{{-- people — есть кому написать (личка, 22.11.2026): поиск находит и людей без переписки, лупа нужна и при коротком списке. --}}
{{-- На ПК экрана «Чатов» (14.12.2026, владелец: «заголовок „Чаты“ убираем, „Написать“ — красиво в боковое меню», как Telegram
     Desktop) строка `x-chat.list-top` скрыта: «Написать» — кружком справа от поиска, аватар XCAR Chat — слева. На телефоне их здесь
     нет, они в `list-top`. --}}
{{-- Аватар XCAR Chat — всегда (без него на ПК не выйти и не открыть профиль), поэтому шапка там есть и у короткого списка.
     «Написать» здесь — только кнопка: шторка выбора одна, в `list-top` (`x-chat.new`), кнопка зовёт её событием `chat-new:open`
     (вторая шторка со всеми людьми удвоила бы список на каждом экране и в живом обновлении строк). --}}
@php $chatApp = \App\Support\Surface::current() === \App\Support\Surface::Chat; @endphp
@if ($count > 5 || $q !== '' || $people || $chatApp)
    <div class="chat-list-head">
        <div class="flex items-center gap-2">
            @if ($chatApp)
                <div class="chat-side-only"><x-ui.me-menu menu="me-menu-side"/></div>
            @endif
            <div class="min-w-0 flex-1"><x-ui.toolbar :search="$search" search-target="#chat-rows-body" :search-url="$url" name="chats" search-open/></div>
            @if ($people)
                <div class="chat-side-only"><button type="button" class="btn btn-accent btn-round size-10 shrink-0 !p-0" data-controller="emit" data-action="emit#send" data-emit-event-param="chat-new:open" aria-label="Написать" title="Написать"><x-ui.icon name="compose" class="size-[22px]"/></button></div>
            @endif
        </div>
    </div>
@endif
