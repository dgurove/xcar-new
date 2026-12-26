{{-- «Новые предложения в Telegram» (владелец 03.11.2026: «либо в телеграме, либо в вацапе, либо и там и там — понятным языком,
     нарисовать, анимировать»; 26.12.2026: «нихера непонятно», чат перерисован, текст и одна кнопка). Сверху чат с ботом, сообщение в нём —
     как настоящее (`Telegram\Offers\Card`, подпись `Caption::forward`), ниже что это и «Подключить Telegram»; открыт WhatsApp — кнопка
     и на него. У каждого канала ожидание и «Готово» (`offers_feed_controller`). Открывают строка в начале «Предложений» и строки
     профиля (offers-feed:open). WhatsApp привязывается тем, откуда пришло сообщение с кодом (`WhatsApp\LinkCode`). --}}
@php
    $user = auth()->user();
    $feed = new \App\Offers\Feed($user);
    $foreign = ! $user->linksOwnTelegram();
    $bot = app(\App\Telegram\Offers\OffersBot::class);
    $start = $feed->telegram() && ! $foreign ? \App\Telegram\StartLink::link($user) : null;
    $group = $feed->whatsapp() ? app(\App\WhatsApp\Sender::class)->group() : ['name' => null, 'invite' => null];
    $groupName = $group['name'] ?: 'XCAR | Предложения';
    // Что ещё не подключено: о том и окно.
    $tg = $feed->telegram() && ! $feed->subscribed();
    $wa = $feed->whatsapp() && ! $feed->linked();
    $where = match (true) {
        $tg && $wa => 'Telegram и WhatsApp',
        $wa => 'WhatsApp',
        default => 'Telegram',
    };
@endphp
@if ($feed->any())
<div class="contents" id="offers-feed" data-controller="sheet offers-feed"
    @if ($foreign)
        data-offers-feed-foreign-value="1"
    @else
        @if ($start) data-offers-feed-tg-app-value="tg://resolve?domain={{ $bot->username() }}&start={{ $start }}" data-offers-feed-tg-web-value="{{ $bot->startUrl($start) }}" @endif
        @if ($feed->whatsapp()) data-offers-feed-wa-app-value="{{ \App\WhatsApp\LinkCode::app($user) }}" data-offers-feed-wa-web-value="{{ \App\WhatsApp\LinkCode::url($user) }}" @endif
    @endif>
    <x-ui.sheet id="offers-feed-sheet" bare>
        {{-- Шторка iOS 26 (18.12.2026, как окна пушей и Telegram): заголовок шага слева и «×», «Не сейчас» — это «×». --}}
        <div class="tg-step" data-offers-feed-target="step" data-step="pick">
            <x-push.step-bar title="Новые предложения в {{ $where }}" controller="offers-feed" action="offers-feed#dismiss"/>
            @if ($tg || ! $wa)
                <x-telegram.chat name="XCAR Предложения" key="Открыть в XCAR" doing="отправляет файл" data-offers-feed-target="scene">
                    <span class="tg-file">
                        <span class="tg-file-icon"><x-ui.icon name="document" class="size-6"/></span>
                        <span class="min-w-0"><span class="tg-file-name truncate">Zeekr 007, 2024.pdf</span><span class="tg-file-meta">1,6 МБ</span></span>
                    </span>
                    Zeekr 007, 2024<br>Москва, 77<br>Автоматическая, Полный, Седан; Электро; 19 000 км<br>2 820 000
                </x-telegram.chat>
            @endif
            <p class="tg-lead">{{ $tg && $wa ? 'Как только появится новая машина, она придёт сообщением.' : ($wa ? 'Как только появится новая машина, она придёт в WhatsApp.' : 'Как только появится новая машина, бот пришлёт её в Telegram.') }} Сообщение можно переслать клиенту</p>
            <div class="flex flex-col gap-2">
                @if ($foreign)<p class="tg-stop" data-offers-feed-target="stop" hidden>Вход как {{ $user->firstName() }}. Подключает менеджер сам, со своего телефона</p>@endif
                @if ($tg)<button type="button" class="btn btn-telegram w-full" data-action="offers-feed#go" data-offers-feed-channel-param="tg"><x-telegram.logo plain/>Подключить Telegram</button>@endif
                @if ($wa)<button type="button" class="btn btn-whatsapp w-full" data-action="offers-feed#go" data-offers-feed-channel-param="wa"><x-whatsapp.logo plain/>Подключить WhatsApp</button>@endif
            </div>
        </div>

        <div class="tg-step" data-offers-feed-target="step" data-step="wait-tg" hidden>
            <x-push.step-bar title="Нажмите «Запустить» в Telegram" controller="offers-feed" action="offers-feed#dismiss"/>
            <p class="tg-lead sm:hidden">Потом вернитесь сюда</p>
            <p class="tg-lead hidden sm:block">Если Telegram на телефоне, наведите камеру на код</p>
            @if ($start)<div class="tg-qr qr hidden sm:block">{!! \App\Support\Qr::svg($bot->startUrl($start)) !!}</div>@endif
            <div class="flex flex-col gap-1">
                <button type="button" class="btn btn-quiet w-full" data-action="offers-feed#go" data-offers-feed-channel-param="tg">Открыть Telegram</button>
                <button type="button" class="btn btn-ghost w-full" data-action="offers-feed#pick">Назад</button>
            </div>
        </div>

        @if ($feed->whatsapp())
            <div class="tg-step" data-offers-feed-target="step" data-step="wait-wa" hidden>
                <x-push.step-bar title="Отправьте сообщение в WhatsApp" controller="offers-feed" action="offers-feed#dismiss"/>
                <p class="tg-lead">Текст уже набран. Потом вернитесь сюда</p>
                @unless ($foreign)<div class="tg-qr qr hidden sm:block">{!! \App\Support\Qr::svg(\App\WhatsApp\LinkCode::url($user)) !!}</div>@endunless
                <div class="flex flex-col gap-1">
                    <button type="button" class="btn btn-quiet w-full" data-action="offers-feed#go" data-offers-feed-channel-param="wa">Открыть WhatsApp</button>
                    <button type="button" class="btn btn-ghost w-full" data-action="offers-feed#pick">Назад</button>
                </div>
            </div>
        @endif

        <div class="tg-step" data-offers-feed-target="step" data-step="done-tg" hidden>
            <x-push.step-bar title="Telegram подключён" controller="offers-feed" action="offers-feed#finish"/>
            <p class="tg-lead">Новые машины будут приходить от бота XCAR Предложения</p>
            <div class="flex flex-col gap-1">
                <button type="button" class="btn btn-accent w-full" data-action="offers-feed#finish">Готово</button>
                @if ($feed->whatsapp() && ! $feed->linked())
                    <button type="button" class="btn btn-ghost w-full" data-action="offers-feed#go" data-offers-feed-channel-param="wa">Добавить и WhatsApp</button>
                @endif
            </div>
        </div>

        @if ($feed->whatsapp())
            <div class="tg-step" data-offers-feed-target="step" data-step="done-wa" hidden>
                <x-push.step-bar title="WhatsApp подключён" controller="offers-feed" action="offers-feed#finish"/>
                <p class="tg-lead">Лично придут персональные предложения и просьбы оценить. Все новые будут в группе «{{ $groupName }}»</p>
                <div class="flex flex-col gap-1">
                    @if ($group['invite'])
                        <a href="{{ $group['invite'] }}" target="_blank" rel="noopener" class="btn btn-whatsapp w-full" data-turbo="false"><x-whatsapp.logo plain/>Вступить в группу</a>
                    @endif
                    <button type="button" class="btn {{ $group['invite'] ? 'btn-ghost' : 'btn-accent' }} w-full" data-action="offers-feed#finish">Готово</button>
                    @if ($feed->telegram() && ! $feed->subscribed())
                        <button type="button" class="btn btn-ghost w-full" data-action="offers-feed#go" data-offers-feed-channel-param="tg">Добавить и Telegram</button>
                    @endif
                </div>
            </div>
        @endif
    </x-ui.sheet>
</div>
@endif
