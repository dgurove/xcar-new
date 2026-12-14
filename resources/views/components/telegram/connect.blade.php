{{-- Подключение Telegram — одна шторка на страницу, в оболочке у того, кому можно подключить (User::canLinkTelegram).
     Три шага в одной шторке: предложение (пример сообщения бота, синяя кнопка, «Не сейчас») → ожидание
     («Нажмите «Запустить»», на ПК QR) → готово. Открывают её события telegram:open (карточка «Сделок», строка
     профиля, настройки), сама — один раз при входе на /offers и /deals и после подтверждения ценой (покупателю — после интереса)
     (User::telegramMoments, telegram_controller). --}}
@php
    $user = auth()->user();
    $bot = app(\App\Telegram\Bot::class);
    $can = $user?->canLinkTelegram() ?? false;
    // Под «Войти как» ссылки привязки нет вовсе: кнопка показывает, что подключает сам человек.
    $foreign = $can && ! $user->linksOwnTelegram();
    $start = $can && ! $foreign ? \App\Telegram\StartLink::link($user) : null;
    $moments = $can ? $user->telegramMoments() : [];
    // Сама шторка — на сайте в списках менеджера, в CRM у модератора на «Предложениях»; с почтой ему есть что получать;
    // в логистике и на парковке — на главном списке (20.10.2026: логисту её не показывали ни разу).
    $surface = \App\Support\Surface::current();
    $carrier = $user && ($user->isLogist() || $user->isContractor() || $user->isDriver());
    $intro = match (true) {
        $surface === \App\Support\Surface::Logistics && $carrier => ['/transports'],
        $surface === \App\Support\Surface::Park => ['/requests', '/'],
        // В CRM — модератору на «Предложениях»; админу шторка сама не открывается (до переезда списка с `/` 04.11.2026
        // `/offers` здесь был редиректом, и общий список ниже в CRM не срабатывал).
        $surface === \App\Support\Surface::Crm => $user?->isModerator() ? ['/offers'] : [],
        (bool) $user?->isModerator() => ['/'],
        default => ['/offers', '/deals'],
    };
    [$head, $lead] = match (true) {
        // Логистика и парковка — по хосту: у человека бывает и роль сайта, а шторка — про то, что он сейчас делает.
        $surface === \App\Support\Surface::Logistics && (bool) $user?->isLogist() => ['Вывозы в Telegram', 'Новые вывозы в своих регионах и когда пора назначить исполнителя'],
        $surface === \App\Support\Surface::Logistics && $carrier => ['Вывозы в Telegram', 'Новое поручение и трек документов сразу в бот'],
        $surface === \App\Support\Surface::Park => ['Заявки в Telegram', 'Новые заявки на приём и выдачу сразу в бот'],
        // Покупателю — машины от менеджера и его ответы (12.10.2026); сама шторка — при входе и после интереса.
        (bool) $user?->isBuyer() => ['Новые автомобили в Telegram', ($user->manager?->shortName() ?? 'Менеджер').' откроет автомобиль или ответит в чате, сообщение придёт сразу'],
        // Менеджеру и супер-покупателю — и новые машины пачкой (21.10.2026).
        (bool) $user?->hasDeals() => ['Новые ТС в Telegram', 'Новые предложения, ваш ход по сделкам и оплаты сразу в бот'],
        // Модератору — заявки с почты прямо в бот (владелец 02.10.2026: вход без пароля не привлекает).
        (bool) $user?->isModerator() => ['Заявки с почты в Telegram', 'Новые заявки от страховых будут приходить в бот'],
        default => ['Счета и оплаты в Telegram', 'Оплаты, выплаты и просроченные счета с кнопкой решения'],
    };
@endphp
@if ($can)
    {{-- Постоянная между визитами: морф после подтверждения ценой не закрывает только что открытую шторку. --}}
    <div class="contents" id="telegram-connect" data-turbo-permanent data-controller="sheet telegram" data-telegram-mode-value="link"
        data-telegram-moments-value='@json($moments)' data-telegram-intro-value='@json($intro)' @if (request()->boolean('reach')) data-telegram-force-value="1" @endif
        @if ($foreign)
            data-telegram-foreign-value="1"
        @else
            data-telegram-app-value="tg://resolve?domain={{ $bot->username() }}&start={{ $start }}"
            data-telegram-web-value="{{ $bot->startUrl($start) }}"
        @endif>
        <x-ui.sheet id="telegram-connect-sheet" bare>
            <div class="tg-step" data-telegram-target="step" data-step="offer">
                <x-telegram.bubble :message="\App\Telegram\Preview::for($user)"/>
                <div class="tg-lead">
                    <h2 class="text-lg" data-telegram-target="title" @if ($user->isBuyer()) data-bid="Ответ менеджера придёт в Telegram" @elseif ($user->hasDeals()) data-bid="Если выберут, сообщение придёт сразу" @endif>{{ $head }}</h2>
                    <p>{{ $lead }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    @if ($foreign)<p class="tg-stop" data-telegram-target="stop" hidden>Вход как {{ $user->firstName() }}. Telegram {{ $user->isManager() ? 'менеджер' : 'человек' }} подключает сам, со своего телефона</p>@endif
                    <button type="button" class="btn btn-telegram w-full" data-action="telegram#go"><x-telegram.logo plain/>Подключить Telegram</button>
                    <button type="button" class="btn btn-ghost w-full" data-action="telegram#dismiss">Не сейчас</button>
                </div>
            </div>

            <div class="tg-step" data-telegram-target="step" data-step="wait" hidden>
                <div class="tg-wait"><x-telegram.logo class="size-full"/></div>
                <div class="tg-lead">
                    <h2 class="text-lg">Нужно нажать «Запустить»</h2>
                    <p>Затем вернуться сюда, всё подключится само</p>
                </div>
                {{-- С компьютера Telegram обычно в телефоне: камерой по коду. --}}
                @if ($start)<div class="tg-qr qr hidden sm:block">{!! \App\Support\Qr::svg($bot->startUrl($start)) !!}</div>@endif
                <div class="flex flex-col gap-1">
                    <button type="button" class="btn btn-quiet w-full" data-action="telegram#go">Открыть Telegram</button>
                    <button type="button" class="btn btn-ghost w-full" data-action="telegram#dismiss">Отмена</button>
                </div>
            </div>

            <div class="tg-step" data-telegram-target="step" data-step="done" hidden>
                <div class="tg-done"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" class="size-9" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>{{-- не значок: галка рисуется по линии анимацией --}}</div>
                <div class="tg-lead">
                    <h2 class="text-lg">Готово, {{ $user->firstName() }}</h2>
                    <p>Первое сообщение уже в Telegram</p>
                </div>
                <button type="button" class="btn btn-accent w-full" data-action="telegram#finish">Отлично</button>
            </div>
        </x-ui.sheet>
    </div>
@endif
