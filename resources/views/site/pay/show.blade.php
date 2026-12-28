{{-- Оплата по ссылке (02.12.2026 переделана по макету А владельца, «как Apple Pay»): сверху карточка «что» строкой — фото
     ТС квадратом, название, «Услуги подбора ТС» или «Счёт №…»; сумма крупно — итог выбранного способа; способы строками
     (`PayController::ways`, 05.12.2026, владелец: «По СБП» первым и выбран, «SberPay», «Банковской картой», «ЮKassa» с её знаком;
     у карты, SberPay и ЮKassa — надбавка, сумма строки — `data-sum`); почта для чека и одна кнопка «Оплатить», у SberPay — зелёная
     Сбера с его логотипом (правила бренда). Способ один (карта через ЮKassa, шлюза Сбера нет) — строк нет, знаки способов под кнопкой.
     Состояния (QR, оплачено, проверяется, ссылка не действует) — та же карточка «что» сверху. Получатель — в подвале.
     Строк счёта и вознаграждения нет: их видит только менеджер. Внизу мелко — чья это оплата и документы: страница открыта без
     входа. Почту для чека спрашиваем здесь, у самого плательщика: ссылка заводится вместе со счётом, и почты может не быть.
     Вернулся со страницы оплаты с отказом — над кнопкой «Оплата не прошла» и почему. Уйти отсюда на сайт нельзя: знак не ссылка,
     документы внизу открываются шторкой (плательщик — покупатель менеджера). СБП — шторкой банков на телефоне и QR на компьютере
     (`sbp-sheet`), страница сама спрашивает, пришла ли оплата. --}}
@php
    use App\Support\Money; use App\Billing\Acquiring\PayLinkState; use App\Billing\Acquiring\PayMethod;
    $attempt = $link->state === PayLinkState::Paid ? $link->attempts->firstWhere('payment_id', $link->payment_id) : null;
    $offer = $invoice->offer;
    // Почта для чека — известная от нас (`payer_email`); введённая здесь не запоминается, пока не оплатили (02.12.2026,
    // владелец). Исключение — QR с компьютера (`?sbp=pick`): только что введённую там подставляем, иначе банки не откроются сразу.
    $known = ($pick ?? false) ? $link->receiptEmail() : $link->payer_email;
    // Не целиком: ссылку могут переслать.
    $mail = $known ? preg_replace_callback('/^(.)(.*)(@.*)$/u', fn ($m) => $m[1].str_repeat('•', min(6, max(1, mb_strlen($m[2])))).$m[3], $known) : null;
    $amount = $link->state === PayLinkState::Paid ? ($link->payment?->amount ?? $link->amount) : $link->amount;
    [$icon, $tone, $title] = match (true) {
        $link->state === PayLinkState::Paid => ['done', 'open', 'Оплачено'],
        $link->state === PayLinkState::Canceled => ['cancel', 'muted', 'Ссылка больше не действует'],
        (bool) $processing => ['wait', 'urgent', 'Банк проверяет оплату'],
        // Новая цена сделки согласована, вознаграждение и подбор ещё делят (28.12.2026).
        (bool) $updating => ['wait', 'urgent', 'Сумма обновляется'],
        default => [null, null, null],
    };
@endphp
<x-pickup.layout title="Оплата" :home="false">
    @php
        $what = $offer ? $offer->titleWithYear() : ($invoice->car_title ?: ($invoice->isService() ? $invoice->receiptTitle() : null));
        // Комиссия без счёта (18.11.2026) — без номера; «Услуги подбора ТС» (02.12.2026, владелец; было «Оплата подбора»).
        $for = $invoice->isDocument() && ! $invoice->isFeeContract() ? 'Счёт '.$invoice->label().' от '.$invoice->issued_at->format('d.m.Y') : 'Услуги подбора ТС';
    @endphp
    @unless ($icon)
        <div class="pay-what">
            @if ($offer)<span class="pay-what-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="48px"/></span>@endif
            <span class="min-w-0 flex-1">@if ($what)<span class="block truncate">{{ $what }}</span>@endif<span @class(['block text-sm text-ink-muted' => $what, 'block' => ! $what])>{{ $for }}</span></span>
        </div>
    @endunless
    @if ($qr)
        <div class="pay-qr" data-controller="reload" data-reload-url-value="/pay/{{ $link->code }}?sbp=1" data-reload-every-value="4000">
            {{-- Сумма копируется нажатием: банк, что не подставил её из ссылки наклейки, просит ввести руками — ровно её, с копейками. --}}
            <x-ui.copy-text class="pay-sum nums" :value="number_format($qr->amount, $qr->amount == floor($qr->amount) ? 0 : 2, ',', '')" done="Сумма в буфере">{{ Money::exact($qr->amount) }}</x-ui.copy-text>
            <span class="pay-qr-code qr">{!! \App\Support\Qr::svg($qr->confirmation_url) !!}</span>
                    </div>
        <x-ui.button :href="$qr->confirmation_url" block class="pay-touch mt-5">Открыть приложение банка</x-ui.button>
        <span class="pay-waiting mt-4 self-center"><span class="pay-waiting-dot" aria-hidden="true"></span>Ждём оплату</span>
        <a href="/pay/{{ $link->code }}" class="mt-2 text-center text-sm text-accent-text">Другой способ оплаты</a>
    @elseif ($icon)
        {{-- Экран состояния (02.12.2026, владелец выбрал макет 2 «живая отметка»: «должно быть прям КРАСИВО»): сверху отметка — у
             «Оплачено» лаймовый круг выпрыгивает, галочка рисуется, расходится кольцо; сумма крупно, под ней когда; ниже карточка
             «что» со способом и тихо куда ушёл чек. Проверяется — оранжевые часы, ссылка не действует — серый крестик. --}}
        @php
            $method = $attempt ? PayMethod::label($attempt->method) : null;
            $paidAt = $link->paid_at ? \Illuminate\Support\Carbon::parse($link->paid_at)->timezone(config('app.timezone')) : null;
        @endphp
        <div class="pay-state">
            <span @class(['pay-mark-big', 'pay-mark-big--'.($link->state === PayLinkState::Paid ? 'ok' : ($processing || $updating ? 'wait' : 'off'))])>
                @if ($link->state === PayLinkState::Paid)
                    <span class="pay-mark-ring" aria-hidden="true"></span>
                    <x-ui.icon name="done" bold class="pay-mark-check sf-draw size-[2.375rem]"/>
                @else
                    <x-ui.icon :name="$icon" class="size-9"/>
                @endif
            </span>
            @if ($link->state === PayLinkState::Canceled || ($updating && ! $processing))
                <h1 class="mt-6 text-xl">{{ $title }}</h1>
            @else
                <span class="pay-sum pay-sum--state nums">{{ Money::exact($amount) }}</span>
                <span class="mt-1 text-ink-muted">@if ($link->state === PayLinkState::Paid)оплачено{{ $paidAt ? ' '.($paidAt->isCurrentYear() ? $paidAt->format('d.m') : $paidAt->format('d.m.Y')).' в '.$paidAt->format('H:i') : '' }}@else{{ Str::lcfirst($title) }}@endif</span>
            @endif
        </div>
        @if ($what || $offer)
            <div class="pay-what pay-what--state">
                @if ($offer)<span class="pay-what-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="40px"/></span>@endif
                <span class="min-w-0 flex-1">@if ($what)<span class="block truncate">{{ $what }}</span>@endif<span class="block truncate text-sm text-ink-muted">{{ $invoice->isDocument() && ! $invoice->isFeeContract() ? 'Счёт '.$invoice->label() : 'Услуги подбора ТС' }}{{ $method ? ', '.$method : '' }}</span></span>
            </div>
        @endif
        @if ($mail && $link->state === PayLinkState::Paid)<span class="mt-4 flex items-center justify-center gap-2 text-sm text-ink-muted"><x-ui.icon name="mail" class="size-4"/>Чек на {{ $mail }}</span>@endif
        @if ($processing || $updating)
            <x-ui.button :href="'/pay/'.$link->code.'?back=1'" block class="mt-5">Обновить</x-ui.button>
        @endif
    @else
        {{-- Сумма один раз (02.12.2026, владелец выбрал «как Apple Pay»): крупно — по выбранному способу (картой — с надбавкой),
             в строках способов и на кнопке сумм нет. Сменили способ — цифры прокручиваются к новой сумме и сумма на миг лаймовая
             (`pay#roll`, владелец: «чтобы быстро прокручивалась и зеленела»); без скрипта — текстом. --}}
        @php
            $choose = count($ways) > 1 || (count($ways) === 1 && ! isset($ways['card']));
            $chosen = array_key_exists((string) old('via'), $ways) ? old('via') : array_key_first($ways);
            $heroSum = $ways[$chosen][1] ?? $amount;
            $sbp = isset($ways['sbp']);
        @endphp
        <div class="pay-main contents" data-controller="sheet pay" data-pay-sdk-value="{{ $sdk }}">
        <span class="pay-sum pay-sum--hero nums" data-pay-target="sum" aria-live="polite">{{ Money::exact($heroSum) }}</span>
        @if ($declined)
            <div class="pay-alert">
                <span class="pay-alert-mark"><x-ui.icon name="close" class="size-4"/></span>
                {{-- QR наклейки не «отклоняется»: вышел срок ожидания, а заплатить могли и другой суммой — «не списаны» не обещаем. --}}
                @if ($declined->provider === 'sbp_link')
                    <span class="min-w-0 flex-1"><span class="block">Оплата по QR не найдена</span><span class="text-sm text-ink-muted">Срок ожидания вышел</span></span>
                @else
                    <span class="min-w-0 flex-1"><span class="block">Оплата не прошла</span><span class="text-sm text-ink-muted">{{ Str::ucfirst($declined->cancelLabel() ?? 'отклонено') }}, деньги не списаны</span></span>
                @endif
            </div>
        @endif
        <form data-ready method="post" action="/pay/{{ $link->code }}" class="pay-form" data-turbo="false" data-pay-target="form" data-action="submit->pay#submit">
            @csrf
            @if ($choose)
                <div class="list pay-ways" role="radiogroup" aria-label="Способ оплаты">
                    @foreach ($ways as $way => [$label, $total])
                        <label class="row pay-way">
                            <input type="radio" name="via" value="{{ $way }}" id="via-{{ $way }}" class="sr-only" data-sum="{{ Money::exact($total) }}" @checked($way === $chosen)>
                            <span class="pay-way-mark"><x-ui.pay-mark :name="['sbp' => 'sbp-color', 'sberpay' => 'sberpay-badge', 'card' => 'card-color'][$way] ?? $way" :class="(['sbp' => 'h-6.5', 'sberpay' => 'h-4.5', 'card' => 'h-4.75', 'yookassa' => 'h-5.5'][$way] ?? 'h-5').' w-auto'"/></span>
                            {{-- Знаки одного веса на глаз (05.12.2026, владелец: «визуально по размеру отличаются»): тонкий СБП выше, залитые плашки ниже. --}}
                            {{-- Пояснение под каждым способом (05.12.2026, владелец): у SberPay — требование Сбера к названию способа. У демо-счёта
                                 (проверка Сбера, 07.12.2026) суммы одинаковые, и слов о комиссии нет: строки только у SberPay. --}}
                            @php $hint = ['sberpay' => 'Быстрая оплата для клиентов Сбера', ...($invoice->is_demo ? [] : ['sbp' => 'Без комиссии', 'card' => 'С комиссией', 'yookassa' => 'С комиссией'])][$way] ?? null; @endphp
                            <span class="min-w-0 flex-1">{{ $label }}@if ($hint)<span class="pay-way-hint">{{ $hint }}</span>@endif</span>
                            <span class="pay-radio" aria-hidden="true"></span>
                        </label>
                    @endforeach
                </div>
            @endif
            {{-- Только почта для чека (18.11.2026, владелец: «плательщика ваще вырезаем… по ссылке просто почта указывается и всё»). --}}
            {{-- Почта уже есть — строкой «Чек на …», как «Контакт» в Apple Pay; нажатие открывает поле (`pay#editMail`). --}}
            @php $mailRow = $mail && ! $errors->has('email'); @endphp
            @if ($mailRow)
                <div class="list"><button type="button" class="row pay-mail" data-pay-target="mailRow" data-action="pay#editMail"><x-ui.icon name="mail" class="size-5 shrink-0 text-ink-muted"/><span class="min-w-0 flex-1 truncate text-left">Чек на {{ $mail }}</span><x-ui.chevron/></button></div>
            @endif
            <div data-pay-target="mailField" @if ($mailRow) hidden @endif>
                {{-- Крестик в поле, как в iOS (владелец): виден, когда в поле что-то есть, стирает одним нажатием. --}}
                <x-ui.field name="email" id="pay-email" label="Почта для чека" type="email" :value="old('email', $known)" autocomplete="email" placeholder="name@mail.ru" required>
                    <x-slot:suffix><button type="button" class="pay-mail-x" data-action="pay#clearMail" aria-label="Стереть почту"><x-ui.icon name="remove" class="size-3"/></button></x-slot:suffix>
                </x-ui.field>
            </div>
            {{-- Кнопка по выбранному способу (05.12.2026, владелец выбрал вариант 1): СБП — чёрная (в тёмной теме белая) «Оплатить по [знак] СБП»,
                 SberPay — зелёная Сбера с его логотипом (правила бренда), карта — наша лаймовая «Оплатить картой» с белой картой, ЮKassa — её
                 синяя «Оплатить в [Ю] Kassa». Какая видна — CSS по отмеченной строке (`.pay-go-*`); без выбора — просто «Оплатить». --}}
            @php $go = $declined ? 'Оплатить ещё раз' : 'Оплатить'; @endphp
            <x-ui.button block class="pay-go">
                <span class="pay-go-text">{{ $go }}</span>
                @if ($choose)
                    <span class="pay-go-way pay-go-sbp">{{ $go }} по<x-ui.pay-mark name="sbp-color" class="pay-go-mark h-6"/>СБП</span>
                    <span class="pay-go-way pay-go-sberpay">{{ $go }}<x-ui.pay-mark name="sberpay-word" class="pay-go-logo"/></span>
                    <span class="pay-go-way pay-go-card">{{ $go }} картой<x-ui.pay-mark name="card-mono" class="pay-go-mark h-4"/></span>
                    <span class="pay-go-way pay-go-yookassa">{{ $go }} в<x-ui.pay-mark name="yookassa-mono" class="pay-go-mark h-4.25"/>Kassa</span>
                @endif
            </x-ui.button>
        </form>
        @if ($sbp)
            @include('site.pay.sbp-sheet', ['amount' => $amount])
        @endif
        </div>
        @error('link')<div class="mt-2 text-center text-sm text-danger">{{ $message }}</div>@enderror
        @if ($failed)<div class="mt-2 text-center text-sm text-danger">Оплата сейчас недоступна, можно повторить через несколько минут</div>@endif
        @unless ($choose)
            <div class="pay-methods mt-3">
                <span><x-ui.pay-mark name="sbp" class="h-4 w-auto"/>СБП</span>
                <span><x-ui.pay-mark name="sberpay" class="h-4 w-auto"/>SberPay</span>
                <span><x-ui.pay-mark name="card" class="h-4 w-auto"/>Карта</span>
            </div>
        @endunless
    @endif

    <div class="mt-auto flex flex-col items-center gap-1 pt-10 text-center text-xs text-ink-muted">
        <span>{{ $self->name }}@if ($self->inn), ИНН {{ $self->inn }}@endif</span>
        <span class="flex gap-3">
            @foreach (['company' => ['О компании', 'О компании'], 'terms' => ['Соглашение', 'Соглашение'], 'privacy' => ['Данные', 'Обработка данных']] as $doc => [$label, $heading])
                <span data-controller="sheet" class="contents">
                    <button type="button" class="hover:text-ink" data-action="sheet#open">{{ $label }}</button>
                    <x-ui.sheet :id="'legal-'.$doc" :title="$heading" tall class="text-left text-base text-ink">
                        @if ($doc === 'company')
                            @include('site.pages.legal.company', ['plain' => true])
                        @else
                            <x-legal.edition/>
                            <div class="legal mt-6">@include('site.pages.legal.'.$doc, ['plain' => true])</div>
                        @endif
                    </x-ui.sheet>
                </span>
            @endforeach
        </span>
    </div>
</x-pickup.layout>
