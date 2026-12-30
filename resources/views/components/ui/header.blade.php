{{-- Шапка всех четырёх хостов одним видом (11.10.2026, владелец: «разные, разного размера»). Телефон: логотип по
     центру, по бокам стеклянные группы кнопок. Десктоп: знак и два ряда капсул — справочное и разделы; «назад» здесь только на
     телефоне, на десктопе он у заголовка (x-ui.back). В CRM у вошедшего вместо логотипа — счётчик задач (`x-task.capsule`,
     15.12.2026): на телефоне капсулой по центру, на ПК двумя пилюлями по рядам (все задачи и просроченные, 16.12.2026). --}}
@props(['back' => null])
@php
    $surface = \App\Support\Surface::current();
    $park = $surface === \App\Support\Surface::Park;
    $site = $surface === \App\Support\Surface::Site;
    $user = auth()->user();
    $path = request()->attributes->get('nav.tab') ?? '/'.ltrim(request()->path(), '/');
    $capsules = \App\Support\Nav::capsules($user);
    $top = \App\Support\Nav::top($user);
    $badges = \App\Support\Nav::badges($user);
    // Логотип ведёт вошедшего в его список (в CRM — в предложения с открытым колесом вкладок, `Surface::brand`), гостя — на первый экран.
    $home = $user ? $surface->brand() : '/';
    $cabinet = \App\Support\Nav::cabinetRoot();
    $isCurrent = fn (array $item) => \App\Support\Nav::isCurrent($item, $path);
    // Тревога «нет покупателя» — ведущим логистику в CRM и логистике, логисту в логистике (`Offers\Binding::alarmsFor`).
    $alarm = \App\Offers\Binding::alarmsFor($user, $surface);
    $letters = \App\Mail\Unhandled::sees($user);
    // Партнёру (поставщик, 07.11.2026) — ни поиска по системе, ни уведомлений: его список ищет лупой сам.
    // В XCAR Chat и XCAR Mail (20.11.2026) — тоже: в них только чаты (почта), искать по системе и читать ленту — в своём приложении.
    $tools = $user && $surface !== \App\Support\Surface::Partner && ! $surface->single();
    // Партнёру шапки нет вовсе (08.11.2026, владелец: «шапка и лого тут не нужны»): у вошедшего остаётся полоса под вырез
    // экрана (`--safe-top`, цвет строки состояния), раздел, профиль, тема и выход — в ряду заголовка (`x-ui.me-menu`).
    // XCAR Chat (20.11.2026, владелец: «шапку надо убрать полностью») — так же: аватар с меню — у заголовка «Чатов».
    // XCAR Mail — так же: аватар — в строке заголовка «Почты».
    $bare = $user && ($surface === \App\Support\Surface::Partner || $surface->single());
@endphp
<header id="header" class="header">
    {{-- Состояние связи — полоса по нижнему краю шапки, вне раскладки (05.11.2026, владелец: надпись «Соединение…» в ряду
         кнопок сдвигала логотип — «очень некрасиво»). Слова — только для экранного диктора. --}}
    <span class="net" aria-live="polite"></span>
    @unless ($bare)
    {{-- Телефон: на всех хостах горизонтальный логотип ровно по центру (1fr | auto | 1fr). Слева колокольчик (и тревога, когда
         горит), в глубине раздела — «‹»; справа тема и аватар кабинета отдельным кружком, как в App Store (18.12.2026, владелец:
         «аватарку „Кабинет“ — в правый верхний угол»; «профиль отдельным кружком, а не в одной плашке с другой кнопкой»). Поиск —
         последним табом «Поиск» (`/search`), «Чаты» CRM — табом, «Избранное» сайта — слева у колокольчика. --}}
    <div class="container-site grid grid-cols-[1fr_auto_1fr] items-center gap-2 py-2 md:hidden">
        <div class="flex items-center justify-self-start">
            @if ($back)
                <span class="header-glass flex items-center">
                    <a href="{{ $back[1] }}" class="header-btn header-sq" aria-label="Назад" title="Назад" data-controller="back" data-action="back#go" data-turbo-action="replace">
                        <x-ui.icon name="back" class="-ml-px size-5"/>
                    </a>
                </span>
            @elseif ($tools)
                <span class="header-glass flex items-center">
                    {{-- Тревога (19.10.2026) — капсулой перед колокольчиком, пока горит. --}}
                    @if ($alarm)<x-ui.header-btn name="alarm"/>@endif
                    <x-ui.header-btn name="notifications" :badges="$badges"/>
                    {{-- Избранное сайта — рядом с колокольчиком, как было до кабинета-аватара (18.12.2026, владелец: «куда пропало
                         избранное из шапки»). --}}
                    @if ($site)<x-ui.header-btn name="favorites" :badges="$badges"/>@endif
                </span>
            @endif
        </div>
        @if ($surface === \App\Support\Surface::Crm && $user)
            {{-- В CRM вместо логотипа — счётчик задач (15.12.2026, владелец: «от надписи CRM избавляемся»). --}}
            <span class="flex justify-self-center"><x-task.capsule/></span>
        @else
            {{-- Логотип всегда ровно посередине экрана (18.12.2026, владелец: «ни в коем случае не может съезжать вбок»): справа тема и
                 аватар (6rem), поэтому на узком экране он ужимается, а не сдвигается, и до кнопки темы остаётся зазор .75rem.
                 15.5rem — поля 2 × 1, по 6 на группу с каждой стороны и зазоры 2 × .75. --}}
            <a href="{{ $home }}" class="header-brand relative flex items-center justify-self-center" aria-label="XCAR"><x-ui.brand wide class="h-10 max-w-[min(9.75rem,calc(100vw_-_15.5rem))] object-contain"/></a>
        @endif
        <div class="flex items-center gap-2 justify-self-end">
            @if (! $user)
                <span class="header-glass flex items-center"><a href="/login" class="header-btn header-sq" aria-label="Войти"><x-ui.icon name="login-as" class="size-[18px]"/></a></span>
            @endif
            {{-- Неразобранные письма — только владельцу, на любом экране (30.12.2026, `Mail\Unhandled`): пока горят, стоят на месте темы —
                 четвёртая кнопка сдвигала логотип и обрезала аватар на 375. --}}
            <span class="header-glass flex items-center">
                @if ($letters)<x-ui.header-btn name="letters"/>@endif
                <x-ui.header-btn name="theme"/>
            </span>
            @if ($user)<x-ui.me-sheet/>@endif
        </div>
    </div>

    {{-- Десктоп --}}
    <div class="header-wide container-site hidden grid-cols-[auto_1fr] items-start gap-1 py-2 md:grid">
        {{-- Компактный знак на два ряда: xcar, P, эвакуатор (широкий — вписан по ширине, `object-contain`) вписаны в одну коробку 64 px, чтобы были одного размера; у CRM без входа — та же
             надпись, что на телефоне, ниже ростом и по центру рядов; с входом — счётчик задач. --}}
        @if ($surface === \App\Support\Surface::Crm && $user)
            <span class="row-span-2 grid shrink-0 grid-rows-subgrid"><x-task.capsule wide/></span>
        @elseif ($surface === \App\Support\Surface::Crm)
            <a href="{{ $home }}" class="header-brand relative row-span-2 mr-2 flex shrink-0 items-center self-center" aria-label="XCAR"><x-ui.brand class="h-9"/></a>
        @else
            <a href="{{ $home }}" class="header-mark row-span-2 mr-2" aria-label="XCAR"><x-ui.brand class="h-16 max-w-16 object-contain"/></a>
        @endif
        <div class="header-row">
            {{-- Поиск — по закрытому: гостю не нужен; на экране самого поиска поле своё, второго в шапке нет. --}}
            @if ($tools && ! request()->is('search'))
            <x-search.box/>
            @endif
            @foreach ($top as $item)
                <a href="{{ $item['href'] }}" class="header-btn header-h flex-1 px-5 text-sm" @if ($isCurrent($item)) aria-current="page" @endif @if (str_starts_with($item['href'], 'http')) data-turbo="false" @endif>{{ $item['label'] }}</a>
            @endforeach
            @if ($user)
                <a href="{{ $cabinet }}" class="header-btn header-h ml-auto min-w-0 gap-2 px-4 text-sm" @if (\App\Support\Nav::inCabinet($path, $user, 'desktop')) aria-current="page" @endif>
                    <x-ui.avatar :user="$user" :size="20"/><span class="truncate">{{ $user->shortName() }}</span>
                </a>
                <form method="post" action="/logout" class="contents header-sq-wrap">@csrf
                    <button type="submit" class="header-btn header-btn-square header-h w-[1.875rem]" aria-label="Выйти"><x-ui.icon name="logout" class="size-4"/></button>
                </form>
            @else
                <a href="/login" class="header-btn header-btn-cta header-h ml-auto px-5 text-sm">Войти</a>
            @endif
            <x-ui.header-btn name="theme" wide/>
        </div>
        <div class="header-row">
            @foreach ($capsules as $item)
                {{-- data-section — раздел с памятью места и снимком (`lib/sections.js`): открывается там, где оставили, сразу. --}}
                <a href="{{ $item['href'] }}" class="header-btn header-h relative flex-1 px-5 text-sm" @if ($isCurrent($item)) aria-current="page" @endif @if (str_starts_with($item['href'], 'http')) data-turbo="false" @else data-section @if ($item['go'] ?? null) data-go="{{ $item['go'] }}" @endif @endif>
                    {{ $item['label'] }}<x-ui.badge :href="$item['href']" :badges="$badges"/>
                </a>
            @endforeach
            @if ($tools)
                @if ($alarm)<x-ui.header-btn name="alarm" wide/>@endif
                @if ($letters)<x-ui.header-btn name="letters" wide/>@endif
                {{-- Квадрата чатов в CRM на ПК нет (16.12.2026, владелец: «у нас уже и так есть кнопка чатов» — капсула «Чаты» в этом же ряду),
                     колокольчик — шириной двух квадратов, число в нём кнопку не двигает. --}}
                <x-ui.header-btn name="notifications" wide :double="! $site" :badges="$badges"/>
                @if ($site)<x-ui.header-btn name="favorites" wide :badges="$badges"/>@endif
            @endif
        </div>
    </div>
    @endunless
</header>
