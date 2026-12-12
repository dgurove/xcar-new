{{-- Чаты как в мессенджере: панель строк (собеседник, ТС, последнее сообщение, бейдж); на широком
     экране справа открытый чат (фрейм chat-screen, split_controller ведёт строки в него), на
     телефоне — либо список, либо экран (current). current = 'new' — экран «написать» по ТС без чата. --}}
@php
    $me = auth()->user();
    $current ??= null;
    $base ??= \App\Chats\Chat::ROOT;
    $chat ??= null;
    $offer ??= null;
    // Пустой экран лички (`/chats/with/{user}`, 22.11.2026): собеседник — тот, кому пишут.
    $with ??= null;
    $other = $chat ? ($chat->isCounterpart($me) ? $chat->user : $chat->manager) : ($with ?? (($offer || $current === 'support') && $me->isBuyer() ? $me->manager : null));
    $name = $chat ? $chat->counterpartName($me) : ($other?->shortName() ?? \App\Chats\Chat::PLATFORM);
    // Шапка ведёт к собеседнику: менеджеру — страница покупателя с возвратом в чат; покупателю и всем,
    // кто пишет площадке, — шторка-контакт; статус там по рабочему времени, а не по seen_at.
    $mine = $chat && $chat->isCounterpart($me);
    // Покупатель мог уйти к другому менеджеру — чат остался, а его страницы у меня больше нет;
    // сотруднику из чата площадки — карточка человека на этом же хосте.
    $link = match (true) {
        ! $mine || ! $other => null,
        $me->isAdmin() => '/account/users/'.$other->id.'?chat='.$chat->id,
        $other->manager_id === $me->id => '/buyers/'.$other->id.'?chat='.$chat->id,
        default => null,
    };
    // В личке (кроме покупателя с его менеджером) — настоящий «в сети» собеседника, а не часы работы площадки.
    $direct = $with || ($chat?->isDirect() && ! $me->isBuyer());
    $status = $mine || $direct ? false : \App\Chats\Hours::presence(feminine: $other === null);
    // Чаты с этим же менеджером — в шторке-контакте; списка на экране открытого чата нет (он ленивым фреймом), поэтому
    // своим запросом (`peers`), а не из строк.
    $others = $mine || ! $other || ! $current ? collect() : ($peers)($other->id)->filter(fn ($c) => $c->id !== $chat?->id);
    // «Администрация XCAR» в списке есть всегда: обращения ещё нет — строка ведёт на пустой экран. Покупателю менеджера —
    // вместо неё его менеджер (12.10.2026, владелец: «покупатель пишет менеджеру, площадку убрать»).
    $q ??= '';
    $supportTo = $me->isBuyer() ? $me->manager : null;
    // При поиске строку без обращения не рисуем: она не совпала ни с чем.
    $support = $chats && !$me->isAdmin() && $q === '' && $chats->doesntContain(fn ($c) => $c->isEnquiry() && $c->manager_id === $supportTo?->id);
    // Кусок экрана (`Chats\ChatFrame`): `screen` — только фрейм переписки, `rows` — только строки для ленивого фрейма списка.
    $frame ??= null;
@endphp
{{-- Чаты — раздел таб-бара (18.11.2026, владелец: «по центру в нижнем тулбаре разместил бы чаты — пользователи очень давно
     просили»; до того экран жил и в кабинете `/account/chats`, и пилюлей «Сделок» `/deals/chats`). Заголовок «Чаты» — у
     списка (`cabinet.chats-split`), у открытого чата на телефоне — своя шапка с «назад» к списку. --}}
@if ($frame === 'rows')
    <turbo-frame id="chat-rows" target="_top">@include('cabinet.chats-list')</turbo-frame>
@elseif ($frame === 'screen')
    @include('chat.frame', ['title' => $current ? $name : 'Чаты', 'pane' => 'cabinet.chats-pane'])
@else
<x-ui.shell :title="$current ? $name : 'Чаты'" :back="$current ? ['Чаты', $base] : false" :heading="false" :back-row="false">
    <x-chat.list-top/>
    @include('cabinet.chats-split')
</x-ui.shell>
@endif
