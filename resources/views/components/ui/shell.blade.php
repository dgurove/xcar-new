{{-- Оболочка страницы: шапка, содержимое с крошками и заголовком, подвал, таб-бар.
     Крошки и подвал — только на сайте: CRM и стоянка не для поисковиков, на
     телефоне вместо подвала — отступ под таб-бар.
     heading по умолчанию равен title; :heading="false" — без заголовка.
     Слот actions — ряд справа от h1 (поделиться, закладка, стрелки); lead — перед текстом h1 (логотип вендора),
     badge — сразу за ним (значок связи x-ui.links).
     back — ['Предложения', '/']: на телефоне слева в шапке «‹ Назад», на
     десктопе круглая «‹» слева от заголовка (x-ui.back). Вложенному экрану шелл ставит его сам: ПК — Nav::backFor,
     телефон — Nav::phoneBack (экран из меню кабинета — назад в кабинет, на ПК он раздел шапки);
     :back — уточнить (для обоих), :phone-back — только для телефона, :back="false" — убрать; :back-row="false" — «назад» только в шапке телефона, без ряда на десктопе.
     :desktop-heading="false" — ряд с h1 только на телефоне (кабинет: на ПК раздел называет пилюля).
     :phone-heading="false" — на телефоне ряд с h1 спрятан: раздел уже назван в таб-баре, его место
     занимает лента пилюль тулбара.
     :detail — список с карточкой строки рядом (App\Support\Detail): всё содержимое слева, фрейм detail справа
     колонкой на ПК и нижним листом на телефоне; пустой фрейм — список во всю ширину.
     Документ не листается (22.10.2026): шапка, #scroller (содержимое и подвал) и таб-бар — три ряда колонки, листается
     только середина. Прокрутка документа в iOS 26–27 таскала fixed-слои за собой (WebKit 297779) — таб-бар уезжал до
     середины экрана; шапка снаружи стоит на месте, когда список отскакивает резинкой. --}}
@props(['title' => null, 'copyTitle' => false, 'textTitle' => false, 'heading' => null, 'count' => null, 'trail' => [], 'narrow' => false, 'back' => null, 'phoneBack' => null, 'backRow' => true, 'phoneHeading' => true, 'desktopHeading' => true, 'cache' => 'no-preview', 'description' => null, 'index' => false, 'detail' => null])
@php
    $heading = $heading === false ? null : ($heading ?? $title);
    // Пустой слот (кабинет передаёт его всегда) — всё равно что нет.
    if (isset($actions) && $actions->isEmpty()) { unset($actions); }
    if (isset($lead) && $lead->isEmpty()) { unset($lead); }
    $site = \App\Support\Surface::current() === \App\Support\Surface::Site;
    // Партнёр — без шапки и таб-бара (08.11.2026): ряд заголовка с «‹» и на телефоне.
    $partner = \App\Support\Surface::current() === \App\Support\Surface::Partner;
    if ($partner) { $phoneHeading = true; }
    // Подвал и крошки — веб-мебель: в установленном приложении их нет (документы — в кабинете).
    $installed = \App\Http\Middleware\MarkInstalled::installed(request());
    $path = '/'.ltrim(request()->path(), '/');
    $phoneBack ??= $back === false ? null : ($back ?? \App\Support\Nav::phoneBack($path, auth()->user()));
    $back = $back === false ? null : ($back ?? \App\Support\Nav::backFor($path, auth()->user()));
    // Фоновый кусок списка (живое обновление строк `X-Live-Rows`, следующая сотня `X-List`): клиент берёт из ответа строки,
    // числа пилюль и таб-бара — шапка, шторки, тосты и остров ему не нужны (17.11.2026: на каждый такой запрос их рисовали
    // целиком). Предзагрузка — нет: её ответ становится страницей.
    // Шторка кабинета по аватару (`x-ui.me-sheet`, фрейм `me-sheet-frame`) — так же: ей нужен только корень кабинета.
    $bare = request()->hasHeader('X-Live-Rows') || request()->hasHeader('X-List') || request()->header('Turbo-Frame') === 'me-sheet-frame';
@endphp
<x-ui.layout :title="$title" :cache="$cache" :description="$description" :index="$index" class="app-shell">
    {{-- Стекло под часами и шапкой, всегда: содержимое #scroller уходит под него (блок «каркас» в kit/shell.css). --}}
    @unless ($bare)<div class="top-glass" aria-hidden="true"></div>@endunless
    @unless ($bare)<x-ui.header :back="$phoneBack"/>@endunless
    <div id="scroller" class="app-scroll">

    {{-- Запас под таб-бар и плашку действий: везде, где нет подвала (у него свой запас) — CRM, стоянка, приложение
         и вошедший на сайте в браузере (подвал только у гостя). --}}
    <main id="main" class="grow relative{{ $site && !$installed && ! auth()->check() ? '' : ' main-app' }}">
        <div {{ $attributes->merge(['class' => 'container-site pt-6 pb-10 sm:pt-8 sm:pb-14'.($narrow ? ' max-w-3xl' : '')]) }}>
            @if ($detail)<div class="split" data-controller="detail" data-action="turbo:frame-load->detail#loaded keydown@window->detail#key click->detail#tap" @if ($detail->open()) data-open @endif><div class="split-main">@endif
            {{-- Крошки — веб-мебель для гостя и поисковиков; у вошедшего экран приложения, «назад» — в шапке. --}}
            @if ($site && !$installed && ! auth()->check())<x-ui.crumbs :trail="$trail"/>@endif
            @php
                // Кнопки тулбара списка (`x-ui.toolbar`: лупа, сортировка, «+») — в ряд заголовка справа, вариант «Б» (18.12.2026,
                // владелец: «месиво с кнопками»). Тулбар помечает их `<!--xcar-head-->`; ряда заголовка нет — остаются в тулбаре.
                $body = (string) $slot;
                $moved = '';
                if (($heading || isset($actions)) && str_contains($body, '<!--xcar-head-->')) {
                    preg_match_all('#<!--xcar-head-->(.*?)<!--/xcar-head-->#s', $body, $found);
                    $moved = implode('', $found[1]);
                    $body = preg_replace('#<!--xcar-head-->.*?<!--/xcar-head-->#s', '', $body);
                } elseif (! $heading && ! isset($actions) && str_contains($body, '<!--xcar-head-->') && str_contains($body, '<!--xcar-title-end-->')) {
                    // Свой заголовок экрана (`title-row` с вкладками — «Оплаты»): кнопки — в его конец, где страница поставила метку.
                    preg_match_all('#<!--xcar-head-->(.*?)<!--/xcar-head-->#s', $body, $found);
                    $body = preg_replace('#<!--xcar-head-->.*?<!--/xcar-head-->#s', '', $body);
                    $body = \Illuminate\Support\Str::replaceFirst('<!--xcar-title-end-->', '<div class="title-actions">'.implode('', $found[1]).'</div>', $body);
                }
            @endphp
            @if ($heading || isset($actions) || ($back && $backRow))
                {{-- Без заголовка и действий ряд нужен только ради круглой «‹» на десктопе: на телефоне она в шапке. --}}
                <div @class(['has-back mb-4 flex-wrap items-center gap-x-4 gap-y-2', 'has-sub' => isset($sub), 'flex' => $heading || isset($actions), 'hidden md:flex' => !$heading && !isset($actions), 'max-md:hidden' => !$phoneHeading && $moved === '', 'md:hidden' => !$desktopHeading && $moved === '' && ! isset($actions), 'flex-nowrap has-tools' => $moved !== ''])>
                    @if ($back)<x-ui.back :back="$back" :phone="$partner || \App\Support\Surface::current()->single()"/>@endif
                    @if ($heading)<h1 @class(["head-title text-xl sm:text-2xl", "is-text" => $textTitle, 'max-md:hidden' => !$phoneHeading && $moved !== '', 'md:hidden' => !$desktopHeading && ($moved !== '' || isset($actions))])>@isset($lead){{ $lead }} @endisset @if ($copyTitle)<x-ui.copy-text>{{ $heading }}</x-ui.copy-text>@else{{ $heading }}@endif{{ $badge ?? '' }}@if ($count !== null) <span class="nums ml-2 text-base font-normal text-ink-muted" data-shell-count>{{ $count }}</span>@endif</h1>@endif
                    {{-- sub — строка под названием (факты документа, 09.11.2026): на ПК второй строкой под заголовком, на телефоне —
                         между заголовком и кнопками действий. --}}
                    @isset($sub)<div {{ $sub->attributes->merge(['class' => 'basis-full order-3 max-md:order-2']) }}>{{ $sub }}</div>@endisset
                    @if ($moved !== '')
                        <div class="head-actions head-tools ml-auto flex shrink-0 items-center gap-2">{!! $moved !!}{{ $actions ?? '' }}</div>
                    @elseif (isset($actions))<div {{ $actions->attributes->merge(['class' => 'head-actions flex w-full flex-wrap items-center gap-1 sm:ml-auto sm:w-auto sm:gap-2'.(isset($sub) ? ' max-md:order-3' : '')]) }}>{{ $actions }}</div>@endif
                </div>
            @endif
            {!! $body !!}
            @if ($detail)</div>{{ $detail->html() }}</div>@endif
        </div>
    </main>

    {{-- Подвал — у сайта для гостя; у вошедшего экран приложения, документы в кабинете (Nav::cabinet). --}}
    @if ($site && !$installed && ! auth()->check())<x-ui.footer/>@endif
    </div>
    {{-- Партнёру (07.11.2026) — только просмотр документов: ни Telegram, ни пушей, ни сделок. --}}
    @if (auth()->check() && ! $bare)
        @if (\App\Support\Surface::current() === \App\Support\Surface::Partner)
            <x-ui.docs/>
        @else
            <x-ui.docs/><x-deal.ask-sheet/><x-telegram.connect/><x-push.offer/><x-users.credentials/>
            @if (\App\Offers\Debts\Freezes::here())<x-ice.dialog/>@endif
            {{-- Вводная новой закупки менеджеру — раз на закупку (`Purchases\PurchaseIntro`, 10.12.2026). --}}
            <x-purchase.intro/>
            @if (\App\Mail\Unhandled::sees(auth()->user()))<x-mail.unhandled/>@endif
        @endif
    @endif
    {{-- Новые лоты Мигторга черновиками — капсула сотрудникам CRM (админы и модераторы, тема `staff`). --}}
    @if (! $bare && auth()->user()?->isStaff() && \App\Support\Surface::current() === \App\Support\Surface::Crm)<x-migtorg.island/>@endif
    {{-- Сделка шторкой поверх приложения одного раздела (XCAR Chat, XCAR Mail): одна на страницу, переходы во фреймах её не трогают. --}}
    @if (! $bare && \App\Support\DealSheet::here() && auth()->check())<x-ui.deal-sheet/>@endif
    {{-- XCAR Chat и XCAR Mail — тоже без таб-бара: раздел один, профиль — аватаром у заголовка. --}}
    {{-- Дом силуэта загрузки (`lib/shape.js`): постоянный пустой узел внутри body — силуэт встаёт под шапку и таб-бар (они парят над
         #scroller, 16.12.2026), а не над ними; на нажатие в body ничего не вставляется, в снимок кэша силуэт не попадает. --}}
    @unless ($bare)<div id="shape-host" class="shape-host" data-turbo-permanent aria-hidden="true"></div>@endunless
    @unless ($partner || \App\Support\Surface::current()->tabless())<div class="bottom-glass" aria-hidden="true"></div><x-ui.tabbar/>@endunless
    @unless ($bare)<x-ui.toasts/>@endunless
</x-ui.layout>
