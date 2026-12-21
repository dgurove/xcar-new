{{-- Профиль — корень кабинета, как «Настройки» в телефоне: сверху карточка человека (аватар меняется касанием и
     сохраняется сразу, имя, чем входит; «Изменить» — шторка с полями), ниже строки группами — разделы кабинета
     (на телефоне), менеджер покупателя, вход и Telegram, отдельной группой «Выйти». Полей на самом экране нет.
     07.10.2026: поля шторок строками (.fields), кнопка .sheet-foot. --}}
@php
    $menu = \App\Support\Nav::cabinetFor($user, 'phone');
    $badges = \App\Support\Nav::badges($user);
@endphp
<x-ui.cabinet title="Профиль" root>
    {{-- Шторка кабинета по аватару в шапке телефона (`x-ui.me-sheet`) берёт этот экран фреймом — обёртка только для её запроса:
         на самой странице второго `me-sheet-frame` рядом со шторкой нет. --}}
    @if ($sheet = request()->header('Turbo-Frame') === 'me-sheet-frame')<turbo-frame id="me-sheet-frame" class="flex flex-col gap-4">@endif
    {{-- Человек — карточкой строкой, как «Apple Account» в App Store (18.12.2026, владелец: «плашка с авой и именем другая»): аватар
         (без фото — залитый человечек, как в шапке), имя, чем входит, «›»; нажатие — «Профиль»: фото, имя и почта. Фото выбирают
         там же и сохраняется сразу (`avatar_controller`); камеры на аватаре больше нет. --}}
    <div class="contents" data-controller="sheet">
        <button type="button" class="me-card" data-action="sheet#open">
            @if ($user->avatarUrl())<x-ui.avatar :user="$user" :size="56"/>@else<x-ui.icon name="tab-profile" class="me-card-blank size-[68px] -m-[6px]"/>@endif
            <span class="me-card-text">
                <span class="me-card-name">{{ $user->name }}</span>
                @if ($sub = $user->phone ? $user->phoneFormatted() : ($user->email ?: $user->login))<span class="me-card-sub">{{ $sub }}</span>@endif
            </span>
            <x-ui.chevron/>
        </button>
        <x-ui.sheet id="profile-edit" title="Профиль">
            <form method="post" action="/account" enctype="multipart/form-data" class="me-photo" data-controller="avatar">
                @csrf @method('put')
                <button type="button" class="me-photo-pick" data-action="avatar#pick" aria-label="Выбрать фото">
                    @if ($user->avatarUrl())<x-ui.avatar :user="$user" :size="88" class="text-3xl" data-avatar-target="circle"/>@else<x-ui.icon name="tab-profile" class="me-card-blank size-[106px] -m-[9px]"/>@endif
                </button>
                <button type="button" class="me-photo-link" data-action="avatar#pick">{{ $user->avatarUrl() ? 'Сменить фото' : 'Выбрать фото' }}</button>
                <input type="file" name="avatar" accept="image/*" class="sr-only" tabindex="-1" data-avatar-target="input" data-action="change->avatar#upload">
            </form>
            @error('avatar')<p class="field-error">{{ $message }}</p>@enderror
            <form method="post" action="/account" class="mt-5 flex flex-col gap-3 text-left">
                @csrf @method('put')
                <div class="fields">
                    <x-ui.field name="first_name" label="Имя" :value="$user->first_name" autocomplete="given-name" required/>
                    <x-ui.field name="last_name" label="Фамилия" :value="$user->last_name" autocomplete="family-name" required/>
                    @if ($user->mayHave('email'))<x-ui.field name="email" label="Почта" type="email" :value="$user->email" autocomplete="email"/>@endif
                </div>
                @if ($user->phone || $user->login)
                    {{-- Чем входит — фактом под полями: телефон и логин здесь не меняют. --}}
                    <div class="flex flex-wrap gap-x-3 px-4 text-sm text-ink-muted">@if ($user->phone)<x-ui.tel :value="$user->phone" class="fact"/>@endif @if ($user->login)<span class="fact nums">{{ $user->login }}</span>@endif</div>
                @endif
                <div class="sheet-foot flex flex-col gap-2">
                    <x-ui.button block>Сохранить</x-ui.button>
                    @if ($user->avatarUrl())
                        <button type="submit" name="remove_avatar" value="1" class="btn btn-ghost text-danger" data-turbo-confirm="Удалить фото?" data-turbo-confirm-label="Удалить">Удалить фото</button>
                    @endif
                </div>
            </form>
        </x-ui.sheet>
    </div>

    {{-- Телефон: разделы кабинета строками — всё, чего нет в таб-баре (на ПК это пилюли и шапка). Переход обычный, не
         заменой: «Назад» на экране раздела вернёт сюда историей. --}}
    @if ($menu)
        <nav class="flex flex-col gap-3 md:hidden" aria-label="Разделы кабинета">
            @foreach ($menu as $group => $links)
                @if ($group !== '')<div class="list-head">{{ $group }}</div>@endif
                <div class="list">
                    @foreach ($links as $link)
                        @php $external = str_starts_with($link['href'], 'http'); @endphp
                        <a href="{{ $link['href'] }}" class="row" @if ($external) data-turbo="false" @endif>
                            <x-ui.row-icon :name="$link['icon']" size="s"/>
                            <span class="min-w-0 flex-1">{{ $link['label'] }}</span>
                            <x-ui.badge :href="$link['href']" :badges="$badges"/>
                            <x-ui.chevron/>
                        </a>
                    @endforeach
                </div>
            @endforeach
        </nav>
    @endif

    @if ($manager)
        {{-- Покупателю — его менеджер; с телефоном вся строка звонит. --}}
        <div class="[&>.list-head]:pt-0">
            <div class="list-head">Менеджер</div>
            <div class="list">
                <x-ui.person-row :user="$manager" :size="44" class="row"/>
            </div>
        </div>
    @endif

    {{-- Вход: пароль, ключи, Telegram, установка — одной группой строк. --}}
    <div class="[&>.list-head]:pt-0">
        <div class="list-head">Вход</div>
        <div class="list">
            <div data-controller="sheet" class="contents">
                <x-ui.sheet-row>
                    <x-ui.row-icon name="password" size="s"/>
                    <span class="min-w-0 flex-1">Сменить пароль</span>
                    <x-ui.chevron/>
                </x-ui.sheet-row>
                <x-ui.sheet id="password" title="Новый пароль">
                    <form data-ready method="post" action="/account/password" class="flex flex-col gap-3">
                        @csrf
                        <div class="fields">
                            <x-ui.field name="current" label="Текущий" type="password" autocomplete="current-password" required/>
                            <x-ui.field name="password" label="Новый" type="password" autocomplete="new-password" required/>
                            <x-ui.field name="password_confirmation" label="Ещё раз" type="password" autocomplete="new-password" required/>
                        </div>
                        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>

            @foreach ($passkeys as $key)
                {{-- Строка ключа и есть кнопка удаления: одно действие — сам элемент, с подтверждением. --}}
                <form method="post" action="/passkey/{{ $key->id }}" class="contents"
                    data-turbo-confirm="Удалить ключ?" data-turbo-confirm-label="Удалить"
                    data-turbo-confirm-text="{{ $key->alias ?: 'Ключ' }}, добавлен {{ $key->created_at->format('d.m.Y') }}. Вход по паролю останется">
                    @csrf @method('delete')
                    <button class="row w-full text-left">
                        <x-ui.row-icon name="passkey" size="s"/>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate">{{ $key->alias ?: 'Ключ' }}</span>
                            <span class="row-sub">
                                @if ($vault = \App\Users\Passkeys::vault($key))<span class="tag">{{ $vault }}</span>@endif
                                @if ($key->disabled_at)
                                    <span class="tag tag-amber">отключён</span>
                                @elseif ($key->last_used_at)
                                    <span class="tag nums">вход {{ \App\Support\Ago::html(\Illuminate\Support\Carbon::parse($key->last_used_at), words: false) }}</span>
                                @else
                                    <span class="tag nums">{{ \App\Support\Ago::html($key->created_at, words: false) }}</span>
                                @endif
                            </span>
                        </span>
                        <x-ui.icon name="delete" class="size-5 shrink-0 text-ink-muted"/>
                    </button>
                </form>
            @endforeach
            <div data-controller="passkey" hidden class="contents">
                <button type="button" class="row w-full text-left" data-action="passkey#register">
                    <x-ui.row-icon name="passkey" size="s"/>
                    <span class="min-w-0 flex-1">Добавить это устройство</span>
                    <x-ui.icon name="add" class="size-5 shrink-0 text-ink-dim"/>
                </button>
            </div>

            <x-telegram.row/>

            <button type="button" class="row w-full text-left" hidden data-pwa-target="install" data-action="pwa#install">
                <x-ui.row-icon name="download" size="s"/>
                <span class="min-w-0 flex-1">Установить приложение</span>
            </button>
        </div>
    </div>

    <x-offers-feed.rows/>

    {{-- «Сбросить приложение» (07.12.2026): снять service worker и кэши у этого телефона, вход остаётся (`app_reset_controller`). --}}
    <form method="get" action="/account" class="list" data-turbo-confirm="Сбросить приложение? Сохранённые экраны удалятся, вход останется" data-controller="app-reset" data-app-reset-now-value="{{ request()->boolean('reset-app') ? 'true' : 'false' }}">
        <input type="hidden" name="reset-app" value="1">
        <button class="row w-full justify-center">Сбросить приложение</button>
    </form>

    <form method="post" action="/logout" class="list" data-turbo-confirm="Выйти?">
        @csrf
        <button class="row w-full justify-center text-danger">Выйти</button>
    </form>
    @if ($sheet)</turbo-frame>@endif
</x-ui.cabinet>
