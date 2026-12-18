{{-- Уведомления на это устройство — окно, как подключение Telegram (20.10.2026, владелец: «для Telegram красивое окошко с
     анимациями, а пуши засунули в настройки — туда никто не заходит»). Одно на страницу, в оболочке у вошедшего.
     Шаги одной шторки: предложение (пример уведомления выезжает сверху, как придёт) → «Разрешите» (браузер спрашивает) →
     пробное и «Видите его?» → готово; «Нет» — где разрешить в этой системе (`lib/push.js` fixSteps) и «Проверить ещё раз»;
     браузер запретил или спрятал запрос — как разрешить для сайта; iPhone не с экрана «Домой» — как добавить.
     Открывают: событие push:open (строка «Не пропускайте…», профиль) и само — на главном списке, если на устройстве
     пушей нет, не чаще раза в неделю и не больше трёх раз (push_offer_controller, память устройства). --}}
@php
    use App\Support\Surface;
    use App\Users\Impersonation;
    $user = auth()->user();
    $on = $user && config('xcar.vapid.public') && ! $user->is_demo && ! Impersonation::active();
    if ($on) {
        $surface = Surface::current();
        $carrier = $user->isLogist() || $user->isContractor() || $user->isDriver();
        // Где окно открывается само — главный список приложения (как шторка Telegram).
        $intro = match ($surface) {
            Surface::Logistics => ['/transports'],
            Surface::Park => ['/requests', '/'],
            Surface::Crm => ['/offers'],
            Surface::Chat => ['/chats'],
            Surface::Mail => ['/work/mail'],
            Surface::Pay => ['/work/money', '/account/money'],
            Surface::Tasks => ['/account/notifications'],
            default => ['/offers', '/deals'],
        };
        [$head, $lead] = match (true) {
            // Тексты обычными словами (18.12.2026, владелец: «„Сначала на экран Домой“ — так люди не говорят, так роботы разговаривают»).
            $surface === Surface::Logistics && $carrier => ['Уведомления о вывозах', 'Новое поручение придёт сразу, даже когда XCAR закрыт'],
            $surface === Surface::Mail => ['Уведомления о письмах', 'Письмо поставщика по машине придёт сразу, даже когда почта закрыта'],
            $surface === Surface::Pay && \App\Billing\PayView::staff($user) => ['Уведомления об оплатах', 'Придёт сразу, когда менеджер сообщит об оплате или поступят деньги'],
            $surface === Surface::Tasks => ['Уведомления о сделках', 'Всё по сделкам придёт сразу, даже когда приложение закрыто'],
            $surface === Surface::Pay => ['Уведомления о счетах', 'Придёт сразу, когда выставят новый счёт или примут оплату'],
            $surface === Surface::Park => ['Уведомления о заявках', 'Новая заявка на приём или выдачу придёт сразу, даже когда XCAR закрыт'],
            $user->isBuyer() => ['Уведомления о новых автомобилях', 'Придёт сразу, когда менеджер откроет автомобиль или ответит'],
            // Без слова «сделка»: окно есть на любой странице, а у ТС, отданной другому, о сделке не говорим (`OfferArchiveTest`).
            $user->hasDeals() => ['Уведомления', 'Придёт сразу, когда выберут подтверждение, нужен ответ или поступят деньги'],
            default => ['Уведомления', 'Важное придёт сразу, даже когда XCAR закрыт'],
        };
        // Пуши были, а подписки не осталось (`User::pushLost`): сказать прямо, что отключились (30.11.2026).
        if ($user->pushLost()) {
            [$head, $lead] = ['Уведомления отключились', 'Браузер перестал присылать их на этот телефон. Включаются снова одной кнопкой'];
        }
        // Пример — то же сообщение, что в окне Telegram (`Telegram\Preview`), строки — текстом.
        $preview = \App\Telegram\Preview::for($user);
        $body = collect($preview['lines'])->map(fn ($l) => trim(strip_tags((string) $l)))->filter()->implode(', ');
    }
@endphp
@if ($on)
    <div class="contents" id="push-offer" data-turbo-permanent data-controller="sheet push-offer" data-push-offer-intro-value='@json($intro)' data-push-offer-user-value="{{ $user->id }}">
        <x-ui.sheet id="push-offer-sheet" bare>
            {{-- Шторка iOS 26 (18.12.2026, по шторке «Apple Account» App Store и макету `notes/mockups/sheets-ios26-2026-12-18.html`,
                 вариант А): у каждого шага заголовок слева и «×» в одной строке, больших лаймовых кругов нет («зачем этот кружок
                 зелёный»), «Не сейчас» и «Закрыть» — это «×». Шаги «где разрешить» — строками в карточке. --}}
            {{-- Предложение: экран с уведомлением, выезжающим сверху. --}}
            <div class="tg-step" data-push-offer-target="step" data-step="offer">
                <x-push.step-bar :title="$head"/>
                <div class="pu-scene" data-push-offer-target="scene" aria-hidden="true">
                    <div class="pu-note pu-note--back"></div>
                    <div class="pu-note">
                        <img src="/pwa/{{ $surface->value }}/icon-192.png" alt="" class="pu-icon">
                        <div class="min-w-0 flex-1">
                            <div class="pu-app"><span>{{ $surface->label() }}</span><span>сейчас</span></div>
                            <b class="pu-title">{{ $preview['title'] }}</b>
                            @if ($body)<span class="pu-body">{{ $body }}</span>@endif
                        </div>
                    </div>
                </div>
                <p class="tg-lead">{{ $lead }}</p>
                <button type="button" class="btn btn-accent w-full" data-action="push-offer#enable">Включить уведомления</button>
            </div>

            {{-- Браузер спрашивает разрешение: показать, куда нажать. --}}
            <div class="tg-step" data-push-offer-target="step" data-step="prompt" hidden>
                <x-push.step-bar title="Нужно разрешение браузера"/>
                <p class="tg-lead">В окне вверху экрана нажать «Разрешить»</p>
            </div>

            {{-- Запрещено или запрос спрятан в адресную строку. --}}
            <div class="tg-step" data-push-offer-target="step" data-step="blocked" hidden>
                <x-push.step-bar title="Уведомления запрещены для сайта" target="blockedTitle"/>
                <ol class="pu-steps" data-push-offer-target="siteSteps"></ol>
                <button type="button" class="btn btn-accent w-full" data-action="push-offer#enable">Попробовать снова</button>
            </div>

            {{-- iPhone в Safari: пуши только у приложения с главного экрана. --}}
            <div class="tg-step" data-push-offer-target="step" data-step="ios" hidden>
                <x-push.step-bar title="Пуш-уведомления"/>
                <x-push.home-screen :surface="$surface"/>
                <p class="tg-lead">Чтобы получать уведомления на телефон, нужно добавить приложение на главный экран</p>
                <ol class="pu-steps pu-steps--icons">
                    <li><x-ui.icon name="share" class="size-6"/>Нажмите «Поделиться» внизу экрана</li>
                    <li><x-ui.icon name="home-screen" class="size-6"/>Выберите «На экран Домой»</li>
                    <li><img src="/pwa/{{ $surface->value }}/icon-192.png" alt="" class="pu-app-icon">Откройте XCAR с главного экрана</li>
                </ol>
                <button type="button" class="btn btn-accent w-full" data-action="push-offer#later">Напомнить позже</button>
            </div>

            {{-- Пробное ушло: видно ли его? --}}
            <div class="tg-step" data-push-offer-target="step" data-step="test" hidden>
                <x-push.step-bar title="Пробное уведомление отправлено"/>
                <p class="tg-lead">Оно появилось на экране?</p>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" class="btn btn-quiet" data-action="push-offer#no">Нет</button>
                    <button type="button" class="btn btn-accent" data-action="push-offer#yes">Да, пришло</button>
                </div>
            </div>

            {{-- Не пришло: браузер получил, система прячет. --}}
            <div class="tg-step" data-push-offer-target="step" data-step="fix" hidden>
                <x-push.step-bar title="Уведомление не показалось"/>
                <p class="tg-lead" data-push-offer-target="browser"></p>
                <ol class="pu-steps" data-push-offer-target="fixSteps"></ol>
                <button type="button" class="btn btn-accent w-full" data-action="push-offer#again">Проверить ещё раз</button>
            </div>

            <div class="tg-step" data-push-offer-target="step" data-step="done" hidden>
                <x-push.step-bar title="Уведомления включены"/>
                <p class="tg-lead">Новое будет приходить на это устройство</p>
                <button type="button" class="btn btn-accent w-full" data-action="push-offer#later">Готово</button>
            </div>
        </x-ui.sheet>
    </div>
@endif
