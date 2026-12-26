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
        // Менеджеру и супер-покупателю — без описания: что приходит, видно по сообщению в чате (26.12.2026, владелец).
        (bool) $user?->hasDeals() => ['Сделки в Telegram', null],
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
            {{-- Шторка iOS 26 (18.12.2026, как окно пушей): у шага заголовок слева и «×» (это «Не сейчас» и «Отмена»), без лаймового
                 круга «Готово» и кольца ожидания. --}}
            <div class="tg-step" data-telegram-target="step" data-step="offer">
                <x-push.step-bar :title="$head" target="title" controller="telegram" action="telegram#dismiss" :data-bid="$user->isBuyer() ? 'Ответ менеджера придёт в Telegram' : ($user->hasDeals() ? 'Если выберут, сообщение придёт сразу' : null)"/>
                <x-telegram.bubble :message="\App\Telegram\Preview::for($user)"/>
                @if ($lead)<p class="tg-lead">{{ $lead }}</p>@endif
                <div class="flex flex-col gap-1">
                    @if ($foreign)<p class="tg-stop" data-telegram-target="stop" hidden>Вход как {{ $user->firstName() }}. Telegram {{ $user->isManager() ? 'менеджер' : 'человек' }} подключает сам, со своего телефона</p>@endif
                    <button type="button" class="btn btn-telegram w-full" data-action="telegram#go"><x-telegram.logo plain/>Подключить Telegram</button>
                </div>
            </div>

            <div class="tg-step" data-telegram-target="step" data-step="wait" hidden>
                <x-push.step-bar title="Осталось нажать «Запустить»" controller="telegram" action="telegram#dismiss"/>
                <p class="tg-lead">В Telegram нажать «Запустить» и вернуться сюда, всё подключится само</p>
                {{-- С компьютера Telegram обычно в телефоне: камерой по коду. --}}
                @if ($start)<div class="tg-qr qr hidden sm:block">{!! \App\Support\Qr::svg($bot->startUrl($start)) !!}</div>@endif
                <button type="button" class="btn btn-quiet w-full" data-action="telegram#go">Открыть Telegram</button>
            </div>

            <div class="tg-step" data-telegram-target="step" data-step="done" hidden>
                <x-push.step-bar title="Telegram подключён" controller="telegram" action="telegram#finish"/>
                <p class="tg-lead">Первое сообщение уже там</p>
                <button type="button" class="btn btn-accent w-full" data-action="telegram#finish">Готово</button>
            </div>
        </x-ui.sheet>
    </div>
@endif
