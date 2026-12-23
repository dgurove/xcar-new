@props(['title' => null, 'cache' => 'no-preview', 'description' => null, 'index' => false])
@php
    $surface = \App\Support\Surface::current();
    // Тема: cookie на общий домен — одна на четыре приложения и известна серверу, поэтому
    // <html class="dark"> и цвет полосы приходят готовыми, без мигания и без подмены мета Turbo.
    $theme = in_array(request()->cookie('theme'), ['dark', 'light'], true) ? request()->cookie('theme') : null;
    // Цвет строки состояния до первой отрисовки = --color-ground в app.css, тёмная с телефона (дальше его ставит resources/js/theme.js);
    // расхождение ловит scripts/blade-lint.php.
    $bar = ['light' => '#f7f7f7', 'dark' => '#000000'];
    // Замок менеджера: состояние и конец окна — свежие на каждой странице (узел замка постоянный и сам их не обновит).
    // Окно замка — только на хосте, открытом человеку: на чужом его встречает стена, а /lock там закрыт.
    // Вид приложения одного раздела — того, чьи экраны в нём (20.11.2026, владелец: «блоки во всю ширину»): XCAR Mail — CRM, XCAR Chat —
    // CRM сотруднику и сайт остальным (`Chat::staffView`); правила `.surface-crm|site` (края, плотность) действуют и там.
    $skin = match ($surface) {
        \App\Support\Surface::Mail => ' surface-crm',
        \App\Support\Surface::Chat => \App\Chats\Chat::staffView(auth()->user()) ? ' surface-crm' : ' surface-site',
        \App\Support\Surface::Pay => \App\Billing\PayView::staff() ? ' surface-crm' : ' surface-site',
        \App\Support\Surface::Tasks => \App\Notifications\TasksView::staff() ? ' surface-crm' : ' surface-site',
        default => '',
    };
    $lock = $surface->opensFor(auth()->user()) ? \App\Users\Access\Lock::state() : null;
    // Одно устройство без полной защиты: окна нет, панель только слушает «вошли с другого».
    $lock ??= \App\Users\Access\Lock::lite(auth()->user()) && \App\Users\Access\Lock::token(request()) ? 'single' : null;
@endphp
<!doctype html>
<html lang="ru" translate="no" class="{{ trim(($theme === 'dark' ? 'dark' : '').(str_contains((string) $attributes->get('class'), 'app-shell') ? ' has-shell' : '')) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover, interactive-widget=resizes-content">
    {{-- Интерфейс только русский: переводчик браузера ломал обрывки («12 д 5 ч», госномера) — 07.10.2026. --}}
    <meta name="google" content="notranslate">
    <meta name="theme-color" content="{{ $bar[$theme ?? 'light'] }}" data-light="{{ $bar['light'] }}" data-dark="{{ $bar['dark'] }}">
    <meta name="view-transition" content="same-origin">
    {{-- Без превью из кэша: иначе advance на виденный адрес рисует снимок, а через миг молча
         подменяет свежим — скачок после анимации. Ответ обычно уже в руках (префетч). --}}
    <meta name="turbo-cache-control" content="{{ $cache }}">
    <meta name="turbo-refresh-method" content="morph">
    <meta name="turbo-refresh-scroll" content="preserve">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="rendered-at" content="{{ now()->timestamp }}">
    @auth @if (config('xcar.net_probes'))<meta name="net-probes" content="{{ json_encode(config('xcar.net_probes')) }}">@endif @endauth
    <meta name="build" content="{{ \App\Http\Pwa\PwaController::build() }}">
    {{-- Спрайт значков для `lib/icon.js` (тот же адрес с версией, что у `x-ui.icon`). --}}
    <meta name="icons" content="{{ \App\Support\Icons::url() }}">
    @if (config('xcar.mercure.subscriber_key'))
    <meta name="mercure-hub" content="/.well-known/mercure">
    <meta name="mercure-topics" content="{{ implode(',', \App\Live\Topics::here(auth()->user(), app(\App\Chats\GuestEnquiry::class)->chat(request())?->id)) }}">
    @endif
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    {{-- Строка состояния прозрачная, как в приложениях iOS (15.12.2026, владелец: «как в dgurov»): страница уходит под часы, у верхнего края
         стекло с растушёвкой (`.top-glass`). Глухую `default` не ставить: 23.12.2026 побыла несколько часов, владелец: «сплошная, а не
         полупрозрачная». Документ с этой метой короче экрана, лечит высота в standalone (блок «каркас» в app.css). iOS читает мету только
         при добавлении на экран «Домой». --}}
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="{{ $surface->short() }}">
    {{-- Иначе iOS делает из цены «1 250 000» телефонную ссылку; номера телефонов — сами tel:. --}}
    <meta name="format-detection" content="telephone=no">
    <title>{{ $title ? "$title | " : '' }}{{ $surface->label() }}</title>
    <link rel="icon" href="/pwa/{{ $surface->value }}/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/pwa/{{ $surface->value }}/favicon.ico" sizes="32x32">
    <link rel="apple-touch-icon" sizes="180x180" href="/pwa/{{ $surface->value }}/apple-touch-icon.png">
    {{-- С cookie: без них iPhone качает манифест отдельным соединением. В установленном приложении он не нужен вовсе — читают его
         при добавлении на экран «Домой», а в Safari подключаем через 6 с после загрузки: и с cookie он уходил новым соединением рядом
         со страницей (22.12.2026, `lib/calm.js`: лишние соединения на запуске замораживают мобильные сети). Не iPhone — сразу. --}}
    <link rel="manifest" href="/manifest.webmanifest" crossorigin="use-credentials">
    <script>
        (() => {
            const link = 'standalone' in navigator && document.querySelector('link[rel="manifest"]');
            if (!link) return;
            link.remove();
            if (!navigator.standalone) addEventListener('load', () => setTimeout(() => document.querySelector('link[rel="manifest"]') || document.head.append(link), 6000), { once: true });
        })();
    </script>
    <x-ui.startup/>
    @auth<meta name="badge-count" content="{{ auth()->user()->badgeCount() }}"><meta name="user-id" content="{{ auth()->id() }}">@unless (auth()->user()->wantsSound())<meta name="banner-sound" content="off">@endunless @endauth
    <meta name="surface" content="{{ $surface->value }}">
    @if ($lock)<meta name="lock" content="{{ $lock }}:{{ \App\Users\Access\Lock::until() ?? 0 }}">@endif
    @if (config('xcar.vapid.public'))<meta name="vapid-key" content="{{ config('xcar.vapid.public') }}">@auth @if (auth()->user()->pushLost())<meta name="push-lost" content="1">@endif @endauth @endif
    <link rel="preload" href="/fonts/sf-pro.woff2" as="font" type="font/woff2" crossorigin>
    @if ($surface !== \App\Support\Surface::Site && ! $index)
    <meta name="robots" content="noindex, nofollow">
    @endif
    @if ($description)
    <meta name="description" content="{{ $description }}">
    <meta property="og:title" content="{{ $title ?? $surface->label() }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:type" content="website">
    @endif
    @if (!$theme)
    {{-- Cookie ещё нет: тема по системе до первой отрисовки, иначе тёмная страница мигает белым. --}}
    <script>
        if (matchMedia('(prefers-color-scheme: dark)').matches) {
            document.documentElement.classList.add('dark');
            document.querySelector('meta[name="theme-color"]').content = @json($bar['dark']);
        }
    </script>
    @endif
    {{-- Во фрейме шторки сделки XCAR Chat — без шапки и таб-бара (`html.is-embedded`), до первой отрисовки. Метка — имя окна
         фрейма (`x-ui.deal-sheet`), а не «я в каком-то фрейме»: чужой фрейм страницу без шапки не получит. --}}
    {{-- Отрисовалась — сказать шторке (`deal_sheet_controller`): до этого фрейм прозрачен поверх силуэта, иначе Safari показывал белый
         пустой фрейм (22.11.2026). Следующий кадр после разбора — первая отрисовка уже есть. --}}
    {{-- `back` — у страницы своя «‹» в строке имени (чат, `.chat-head`): шторка прячет свою строку с «‹» (`is-own-back`), «‹» чата
         закрывает шторку (`back_controller`, 04.12.2026, владелец: «‹» в строке имени перед аватаркой). Переходы Turbo внутри
         фрейма шлют сигнал заново (`turbo:load`): чат → сделка возвращает шторке её «‹». --}}
    {{-- Сторож стилей (14.12.2026, Катя: CRM с iPhone без стилей и скриптов, а ни один запрос crm.xcar.ru до сервера не доходил —
         их держал воркер телефона, картинки с xcar.ru шли мимо него и грузились). Стоит до стилей и не зависит ни от воркера, ни
         от файлов сборки: окно под воркером, а стилей (`--color-bar`) нет и через 8 с — воркер снять, кэши стереть, час без
         воркера (`sw:off`, как «Сбросить приложение»), перезагрузить; не чаще раза в 10 минут. Следующая загрузка уже без
         воркера пишет случай в журнал `net` (`net:failures`, ошибка `no-css`). --}}
    <script>
        (() => {
            const sw = navigator.serviceWorker, ls = window.localStorage;
            try {
                const done = JSON.parse(ls.getItem('css-heal-report') || 'null');
                if (done && !sw?.controller && navigator.sendBeacon?.('/client/failed', new Blob([JSON.stringify({ _token: document.querySelector('meta[name="csrf-token"]')?.content, kind: 'net', ...done })], { type: 'application/json' }))) ls.removeItem('css-heal-report');
            } catch {}
            if (!sw?.controller || window.top !== window.self) return;
            const started = Date.now();
            setTimeout(() => {
                if (getComputedStyle(document.documentElement).getPropertyValue('--color-bar').trim()) return;
                try {
                    if (Date.now() - Number(ls.getItem('css-heal') || 0) < 600_000) return;
                    ls.setItem('css-heal', String(Date.now()));
                    ls.setItem('sw:off', String(Date.now() + 3600_000));
                    ls.setItem('css-heal-report', JSON.stringify({ url: location.pathname + location.search, at: started, waited: Date.now() - started, error: 'no-css', sw: true, app: matchMedia('(display-mode: standalone)').matches || !!navigator.standalone }));
                } catch {}
                const reload = () => location.reload();
                setTimeout(reload, 3000);
                sw.getRegistrations().then((list) => Promise.all(list.map((r) => r.unregister()))).catch(() => {}).then(() => {
                    window.caches?.keys().then((keys) => keys.forEach((k) => caches.delete(k))).catch(() => {});
                    setTimeout(reload, 300);
                });
            }, 8000);
        })();
    </script>
    <script>if (window.name === 'xcar-deal'&& window.top !== window.self) { document.documentElement.classList.add('is-embedded'); const ready = () => parent.postMessage({ xcar: 'deal-ready', back: !!document.querySelector('.chat-head') }, '*'); addEventListener('DOMContentLoaded', () => requestAnimationFrame(() => setTimeout(ready))); addEventListener('turbo:load', ready); }</script>
    {{-- Стили не пришли (21.12.2026, владелец в Дубае через польскую eSIM: app.css 90 КБ шёл 20–36 с и обрывался, Safari
         рисовал голую страницу с огромным логотипом). Ошибка загрузки стилей или 8 с без них — страница под экраном «Сервер
         не отвечает» (свои стили в строке, файл сборки не нужен), стили — новым запросом, по одному за раз; пришли — экран
         уходит, а если и скрипты не дошли (`window.Stimulus` нет) — перезагрузка, файлы уже в кэше браузера. Сторож воркера
         выше по-прежнему снимает воркер, если стилей нет под ним. --}}
    <script>
        (() => {
            const root = document.documentElement;
            const styled = () => !!getComputedStyle(root).getPropertyValue('--color-bar').trim();
            let note = null;
            const fail = () => {
                if (note || styled()) return;
                note = document.createElement('div');
                note.setAttribute('role', 'status');
                note.textContent = 'Сервер не отвечает';
                note.style.cssText = 'position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;'
                    + 'font:15px/20px -apple-system,system-ui,sans-serif;color:#8a8a8e;background:' + (root.classList.contains('dark') ? '#000' : '#f7f7f7');
                root.append(note);
                const first = document.querySelector('link[rel="stylesheet"][href*="/build/assets/"]');
                const href = first?.href;
                let tries = 0, pending = null, since = 0, next = 0, styledAt = 0;
                // Повтор пришёл, а первый запрос стилей ещё висит: он держит скрипты модуля (Chromium) и не даёт применить
                // пришедшие стили (WebKit). Вместо него — его копия: созданная скриптом, она ничего не держит, а разметка та же,
                // и Turbo при следующем переходе не видит «новой сборки» (иначе полная перезагрузка по кругу).
                const unstick = () => {
                    if (!first?.isConnected || first.sheet) return;
                    first.replaceWith(first.cloneNode());
                };
                const watch = setInterval(() => {
                    if (styled()) {
                        unstick();
                        if (window.Stimulus) { clearInterval(watch); note.remove(); return; }
                        styledAt ||= Date.now();
                        if (Date.now() - styledAt < 4000) return;
                        clearInterval(watch);
                        // Скрипты так и не пришли — перезагрузка, но не чаще раза в минуту: иначе на плохой связи петля.
                        try {
                            if (Date.now() - Number(sessionStorage.getItem('css-retry-reload') || 0) < 60_000) return note.remove();
                            sessionStorage.setItem('css-retry-reload', String(Date.now()));
                        } catch {}
                        return location.reload();
                    }
                    if (!href || Date.now() < next || (pending && Date.now() - since < 10_000)) return;
                    pending?.remove();
                    const link = pending = document.createElement('link');
                    since = Date.now();
                    link.rel = 'stylesheet';
                    link.href = href + (href.includes('?') ? '&' : '?') + 'retry=' + (++tries);
                    link.onload = () => { if (pending === link) pending = null; unstick(); };
                    link.onerror = () => { link.remove(); if (pending === link) pending = null; next = Date.now() + 2000; };
                    document.head.append(link);
                }, 1000);
            };
            addEventListener('error', (e) => { if (e.target?.tagName === 'LINK' && e.target.rel === 'stylesheet') fail(); }, true);
            setTimeout(fail, 8000);
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body data-controller="{{ trim('pwa '.$attributes->get('data-controller')) }}" data-nav-tab="{{ \App\Support\Nav::currentTab(auth()->user()) }}" {{ $attributes->except('data-controller')->merge(['class' => 'antialiased surface-'.$surface->value.$skin.(request()->attributes->get('chat-page') ? ' chat-open' : '').(request()->attributes->get('chat-car') ? ' chat-with-car' : '').(request()->attributes->get('chats-wide') ? ' chats-wide' : '')]) }}>
    {{ $slot }}
    @if ($as = \App\Users\Impersonation::current())
        {{-- Админ в чужом кабинете: плашка на каждом экране, чтобы не забыть, за кого действуешь (место — .impersonation). --}}
        <form method="post" action="/login/as/exit" data-turbo="false" data-turbo-permanent id="impersonation" class="impersonation">
            @csrf
            <x-ui.avatar :user="$as->user" :size="28"/>
            <span class="impersonation-name">В кабинете {{ $as->user->name }}</span>
            <button type="submit" class="impersonation-exit">Выйти</button>
        </form>
        <div class="impersonation-room" aria-hidden="true"></div>
    @endif
    @if ($lock)<x-lock.panel/>@endif
</body>
</html>
