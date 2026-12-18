@php use App\Users\Role; use App\Http\Admin\UserController; $me = auth()->user(); $link = session('password_link'); $base = UserController::base(); $park = \App\Support\Surface::current() === \App\Support\Surface::Park; @endphp
{{-- Пользователи — один экран CRM, сайта и парковки (31.10.2026); на парковке — только её люди, роль — на парковке.
     Пилюля «Ссылки» — все пригласительные ссылки тем же списком, что в кабинете (x-invites.list): первая строка — новая,
     менеджеру или покупателю от имени менеджера; на парковке — её ссылки управляющему и приёмщику. --}}
<x-ui.cabinet title="Пользователи">
    <x-ui.toolbar :sort="$sort" :pills="$pills" :pill="$preset" pill-param="preset" :counts="$counts" name="users" :facets="$facets" search="Имя, логин, телефон, почта">
        <x-slot:actions>
            {{-- Руками людей не заводят: только пригласительной ссылкой — кнопка ведёт к ним. --}}
            {{-- Группы есть — «+» меню «Добавить человека» / «Новая группа» (18.12.2026, владелец: «Новая группа» строкой списка —
                 «месиво»; одно «+» справа в заголовке, как в iOS). --}}
            @if ($preset !== 'invites' && $groupKind && ! request('q'))
                <x-ui.more id="users-add" label="Добавить">
                    <x-slot:trigger><button type="button" class="btn btn-s btn-accent btn-round title-add shrink-0" data-action="sheet#open" aria-label="Добавить" aria-haspopup="dialog" aria-controls="users-add"><x-ui.icon name="add" class="size-5"/></button></x-slot:trigger>
                    <a href="{{ \App\Http\Cabinet\InviteController::home() }}&add=1" class="menu-item w-full" role="menuitem" data-turbo-action="replace"><x-ui.icon name="person" class="size-5"/>Добавить человека</a>
                    <button type="button" class="menu-item w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="group-new-{{ $groupKind }}:open"><x-ui.icon name="people" class="size-5"/>Новая группа</button>
                </x-ui.more>
            @elseif ($preset !== 'invites')<x-ui.title-add label="Добавить человека" :href="\App\Http\Cabinet\InviteController::home().'&add=1'" data-turbo-action="replace"/>@endif
        </x-slot:actions>
    </x-ui.toolbar>

    <div id="list" class="contents">
    {{-- Доступ менеджеров (Access\Lock): одно устройство (08.10.2026) и полная защита — одно устройство, вход только
         через Telegram, окно 15 минут (07.10.2026). Полная включает одно устройство сама: его тумблер тогда неактивен. --}}
    @if ($groupKind === \App\Users\UserGroup::MANAGERS && ! request('q') && config('xcar.lock.enabled'))
        <div>
            <div class="list-head pt-0">Доступ</div>
            <div class="list">
                <form method="post" action="{{ $base }}/single-device" data-controller="autosubmit" class="contents">
                    @csrf @method('put')
                    <label class="row row-switch">
                        <x-ui.row-icon name="mobile"/>
                        <span class="min-w-0 flex-1">Вход только с одного устройства</span>
                        <input type="hidden" name="on" value="0">
                        <input type="checkbox" name="on" value="1" class="switch" @checked(\App\Users\Access\Lock::single()) @disabled(\App\Users\Access\Lock::enabled()) data-action="change->autosubmit#submit">
                    </label>
                </form>
                <form method="post" action="{{ $base }}/lock" data-controller="autosubmit" class="contents">
                    @csrf @method('put')
                    <label class="row row-switch">
                        <x-ui.row-icon name="password"/>
                        <span class="min-w-0 flex-1">Одно устройство, вход через Telegram, {{ \App\Users\Access\Lock::minutes() }} {{ \App\Support\Plural::of(\App\Users\Access\Lock::minutes(), ['минута', 'минуты', 'минут']) }}</span>
                        <input type="hidden" name="on" value="0">
                        <input type="checkbox" name="on" value="1" class="switch" @checked(\App\Users\Access\Lock::enabled()) data-action="change->autosubmit#submit">
                    </label>
                </form>
            </div>
        </div>
    @endif
    {{-- Пригласить менеджеров в оба бота (21.10.2026, владелец: «скинул ссылку на бота — и менеджеры залогинились»): в боте
         «Запустить» и «Войти через XCAR» (`ConnectLink`). --}}
    @php
        $mainBot = app(\App\Telegram\Bot::class)->startUrl('hi');
        $offersBot = app(\App\Telegram\Offers\OffersBot::class)->startUrl('hi');
    @endphp
    @if ($groupKind === \App\Users\UserGroup::MANAGERS && ! request('q') && $mainBot && $offersBot)
        <div>
            <div class="list-head pt-0">Telegram</div>
            <div class="list">
                @php $botsText = "Боты XCAR, чтобы не пропускать новые ТС и сделки:\n1. {$mainBot} сделки, ваш ход, оплаты и чаты\n2. {$offersBot} новые предложения"; @endphp
                <x-ui.share-link variant="row" url="В каждом «Запустить», затем «Войти через XCAR»" title="Боты XCAR" done="Текст в буфере" icon="send"
                    :text="$botsText" label="Пригласить в ботов Telegram" :sub="$mainBot.' и '.$offersBot"/>
            </div>
        </div>
    @endif
    @if ($groupKind && ! request('q'))<x-admin.user-groups :groups="$groups" :kind="$groupKind"/>@endif
    @if ($preset === 'invites' && $park)
        @include('admin.users.park-invites')
    @elseif ($preset === 'invites')
        <x-invites.list :invites="$invites" admin :managers="$managers" :fresh="$fresh"/>
    @elseif ($users->isEmpty())
        <x-ui.empty>{{ request('q') ? 'Никого не нашлось' : ($preset === 'buyers' ? 'Покупателей пока нет' : 'Никого нет') }}</x-ui.empty>
    @else
        <section>
        {{-- Под группами — люди своим блоком с заголовком; отступ между блоками — gap экрана. --}}
        @if ($groupKind && ! request('q'))<div class="list-head pt-0">{{ $groupKind === \App\Users\UserGroup::MODERATORS ? 'Сотрудники' : 'Менеджеры' }}</div>@endif
        <div class="list">
            @foreach ($users as $user)
                <div class="row" data-controller="sheet" data-action="user-{{ $user->id }}:open@window->sheet#open" data-search-row>
                    <x-ui.avatar :user="$user" :size="36"/>
                    <div class="min-w-0 flex-1">
                        <a href="{{ $base }}/{{ $user->id }}" class="block truncate tap-row">{{ $user->name }}</a>
                        {{-- Всё о человеке одной строкой текста: роль, чей покупатель, логин, телефон, почта, покупатели, группы. --}}
                        <div class="row-sub">
                            @if ($park)
                                <span class="{{ $user->isParkAdmin() ? 'text-accent-text' : '' }}">{{ \App\Park\Roles::label($user) }}</span>
                            @else
                                <span class="{{ $user->isAdmin() ? 'text-accent-text' : '' }}">{{ mb_strtolower($user->rolesLabel()) }}</span>
                                {{-- Поставщик — с вендором (partner.xcar.ru): «поставщик АльфаСтрахование». --}}
                                @if ($user->isSupplier() && $user->vendor)<span>{{ $user->vendor->name }}</span>@endif
                            @endif
                            {{-- Когда был (30.10.2026, владелец: управляющий две недели не заходил, а видно не было): неделя и больше — красным. --}}
                            {{-- Покупателю без доступа «не заходил» красным — ложная тревога: войти он не может (11.11.2026). --}}
                            @if ($user->isApproved() && $user->hasBuyerAccess())
                                @php $away = $user->awayDays(); @endphp
                                <a href="{{ $base }}/{{ $user->id }}?pill=activity" class="whitespace-nowrap {{ $away === null || $away >= 7 ? 'text-danger' : '' }}">{{ match (true) { $away === null => 'не заходил', $away >= 7 => 'не заходил '.$away.' '.\App\Support\Plural::of($away, ['день', 'дня', 'дней']), default => $user->seenLabel() } }}</a>
                            @endif
                            {{-- Отклик за две недели (21.10.2026): сколько открытых ему предложений открыл; мало — красным, звонить. --}}
                            @if (($r = $responses[$user->id] ?? null) && $r->shareLabel())<span class="{{ $r->low() ? 'text-danger' : 'text-ink' }}">открыл {{ $r->shareLabel() }}</span>@endif
                            @if ($user->isBuyer() && $user->manager)<a href="{{ $base }}?preset=buyers&manager={{ $user->manager_id }}" class="text-ink">{{ $user->manager->shortName() }}</a>@endif
                            @if ($user->isBuyer() && $user->isApproved() && ! $user->hasBuyerAccess())<span>без доступа</span>@endif
                            @if ($user->login)<span>{{ $user->login }}</span>@endif
                            @if ($user->phone)<x-ui.tel :value="$user->phone"/>@endif
                            @if ($user->email)<x-ui.email :value="$user->email"/>@endif
                            @if ($user->telegram_username)<a href="https://t.me/{{ $user->telegram_username }}" target="_blank" rel="noopener" data-turbo="false">{{ '@'.$user->telegram_username }}</a>@elseif ($user->telegram_chat_id)<span>Telegram</span>@endif
                            @if ($user->isManager() && isset($user->buyers_count))<a href="{{ $base }}?preset=buyers&manager={{ $user->id }}" class="text-ink">{{ $user->buyers_count }} {{ \App\Support\Plural::of($user->buyers_count, ['покупатель', 'покупателя', 'покупателей']) }}</a>@endif
                            @if ($user->isPending() || $user->isBuyer() || $user->isSuperBuyer())<span class="nums">с {{ \App\Support\Ago::html($user->created_at, words: false) }}</span>@endif
                            @foreach ($user->userGroups as $g)<span class="text-ink">{{ $g->name }}</span>@endforeach
                        </div>
                    </div>
                    @if ($user->isPending())<x-ui.state tone="urgent" class="shrink-0">Ждёт</x-ui.state>@elseif ($user->isRejected())<x-ui.state tone="danger" class="shrink-0">Отклонён</x-ui.state>@endif
                    @if (!$user->isApproved() && !$user->is($me))
                        <x-admin.user-access :user="$user" :base="$base"/>
                    @endif
                    <x-ui.more :id="'user-more-'.$user->id" label="Действия с человеком" class="more-pill--bare"><button type="button" class="menu-item w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="user-{{ $user->id }}:open"><x-ui.icon name="edit" class="size-5"/>Изменить</button></x-ui.more>
                    <x-admin.user-sheet :user="$user" :managers="$managers" :link="$link" :base="$base" :me="$me" :to-manager-blockers="$toManagerBlockers"/>
                </div>
            @endforeach
        </div>
        </section>
        <x-ui.pager :of="$users"/>
    @endif
    </div>
</x-ui.cabinet>
