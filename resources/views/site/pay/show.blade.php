{{-- Оплата по ссылке, как экран оплаты в приложении: карточка — фото ТС кружком, что это, счёт и сумма крупно; ниже кому,
     кто платит и куда придёт чек; «Оплатить N» и способы значками. Оплачено, проверяется, ссылка не действует — экран
     состояния с большим кружком вместо кнопки. Строк счёта и вознаграждения нет: их видит только менеджер. Внизу мелко —
     чья это оплата и документы: страница открыта без входа. Кто платит и почту для чека спрашиваем здесь, у самого
     плательщика: ссылка заводится вместе со счётом, и почты может не быть. Известные — уже в полях. Вернулся с ЮKassa
     с отказом — над кнопкой «Оплата не прошла» и почему, кнопка та же. Уйти отсюда на сайт нельзя: знак не ссылка,
     документы внизу открываются шторкой (плательщик — покупатель менеджера). Счёт ПРАЙМа — две кнопки: «по СБП» (шлюз Сбера,
     «Плати QR» или наклейка, без надбавки) и «Картой или SberPay» (ЮKassa, сумма с надбавкой — `$card`). QR — на этой же странице: на телефоне кнопка в приложение банка, на ПК код;
     страница перечитывается сама, пока не оплачено (`reload` every). --}}
@php
    use App\Support\Money; use App\Billing\Acquiring\PayLinkState; use App\Billing\Acquiring\PayMethod;
    $attempt = $link->state === PayLinkState::Paid ? $link->attempts->firstWhere('payment_id', $link->payment_id) : null;
    $offer = $invoice->offer;
    // Почта для чека — не целиком: ссылку могут переслать.
    $mail = $link->payer_email ? preg_replace_callback('/^(.)(.*)(@.*)$/u', fn ($m) => $m[1].str_repeat('•', min(6, max(1, mb_strlen($m[2])))).$m[3], $link->payer_email) : null;
    $amount = $link->state === PayLinkState::Paid ? ($link->payment?->amount ?? $link->amount) : $link->amount;
    [$icon, $tone, $title] = match (true) {
        $link->state === PayLinkState::Paid => ['check', 'open', 'Оплачено'],
        $link->state === PayLinkState::Canceled => ['x', 'muted', 'Ссылка больше не действует'],
        (bool) $processing => ['clock', 'urgent', 'Банк проверяет оплату'],
        default => [null, null, null],
    };
@endphp
<x-pickup.layout title="Оплата" :home="false">
    @if ($qr)
        <div class="box money-hero !p-6" data-controller="reload" data-reload-url-value="/pay/{{ $link->code }}?sbp=1" data-reload-every-value="4000">
            <span class="text-sm text-ink-muted">{{ $invoice->isDocument() ? 'Счёт '.$invoice->label().' от '.$invoice->issued_at->format('d.m.Y') : 'Оплата подбора' }}</span>
            {{-- Сумма копируется нажатием: банк, что не подставил её из ссылки наклейки, просит ввести руками — ровно её, с копейками. --}}
            <x-ui.copy-text class="nums mt-2 text-[32px] font-semibold leading-tight" :value="number_format($qr->amount, $qr->amount == floor($qr->amount) ? 0 : 2, ',', '')" done="Сумма в буфере">{{ Money::exact($qr->amount) }}</x-ui.copy-text>
            <span class="mt-4 hidden w-56 md:block [&_svg]:h-auto [&_svg]:w-full">{!! \App\Support\Qr::svg($qr->confirmation_url) !!}</span>
            <span class="mt-3 flex items-center gap-1.5 text-sm text-ink-muted"><x-ui.pay-mark name="sbp" class="h-4 w-auto"/>СБП</span>
        </div>
        <x-ui.button :href="$qr->confirmation_url" block class="mt-4 md:hidden">Открыть приложение банка</x-ui.button>
        <span class="mt-4 flex items-center justify-center gap-2 text-sm text-ink-muted"><x-ui.icon name="clock" class="size-4"/>Ждём оплату</span>
        <a href="/pay/{{ $link->code }}" class="mt-2 text-center text-sm text-ink-muted">Другой способ оплаты</a>
    @elseif ($icon)
        <div class="money-hero py-6">
            <span class="row-icon row-icon-{{ $tone ?: 'plain' }} mb-3 !size-20"><x-ui.icon :name="$icon" class="size-10"/></span>
            <h1 class="text-2xl">{{ $title }}</h1>
            @if ($link->state !== PayLinkState::Canceled)<span class="nums text-[32px] font-semibold leading-tight">{{ Money::exact($amount) }}</span>@endif
            @if ($link->state === PayLinkState::Paid)
                <span class="text-ink-muted">{{ \App\Support\Ago::html($link->paid_at, true, words: false) }}@if ($attempt) {{ PayMethod::label($attempt->method) }}@endif</span>
            @endif
        </div>
        @if ($processing)
            <x-ui.button :href="'/pay/'.$link->code.'?back=1'" block>Обновить</x-ui.button>
        @endif
    @else
        <div class="box money-hero !p-6">
            @if ($offer)<span class="money-hero-photo"><x-offer.photo :media="$offer->mainPhoto()" :cat="$offer->category()->icon()" sizes="64px"/></span><span class="font-medium">{{ $offer->titleWithYear() }}</span>@elseif ($invoice->car_title)<span class="font-medium">{{ $invoice->car_title }}</span>@elseif ($invoice->isService())<span class="font-medium">{{ $invoice->receiptTitle() }}</span>@endif
            {{-- Комиссия без счёта (18.11.2026) — «Оплата подбора», без номера. --}}
            <span class="text-sm text-ink-muted">{{ $invoice->isDocument() ? 'Счёт '.$invoice->label().' от '.$invoice->issued_at->format('d.m.Y') : 'Оплата подбора' }}</span>
            <span class="nums mt-2 text-[32px] font-semibold leading-tight">{{ Money::exact($amount) }}</span>
        </div>
        @if ($declined)
            <div class="mt-4 flex items-center gap-3 rounded-(--radius-l) bg-danger/10 p-4">
                <x-ui.icon name="x" class="size-5 shrink-0 text-danger"/>
                {{-- QR наклейки не «отклоняется»: вышел срок ожидания, а заплатить могли и другой суммой — «не списаны» не обещаем. --}}
                @if ($declined->provider === 'sbp_link')
                    <span class="min-w-0 flex-1"><span class="block font-medium">Оплата по QR не найдена</span><span class="text-sm text-ink-muted">Срок ожидания вышел</span></span>
                @else
                    <span class="min-w-0 flex-1"><span class="block font-medium">Оплата не прошла</span><span class="text-sm text-ink-muted">{{ Str::ucfirst($declined->cancelLabel() ?? 'отклонено') }}, деньги не списаны</span></span>
                @endif
            </div>
        @endif
        <form method="post" action="/pay/{{ $link->code }}" class="mt-4 flex flex-col gap-3" data-turbo="false">
            @csrf
            {{-- Только почта для чека (18.11.2026, владелец: «плательщика ваще вырезаем… по ссылке просто почта указывается и всё»). --}}
            <x-ui.field name="email" id="pay-email" label="Почта для чека" type="email" :value="old('email', $link->payer_email)" autocomplete="email" required/>
            @if ($sbp)
                <x-ui.button block name="via" value="sbp">{{ $declined ? 'Оплатить ещё раз по СБП' : 'Оплатить по СБП '.Money::exact($amount) }}</x-ui.button>
                <x-ui.button variant="secondary" block name="via" value="card">Картой или SberPay {{ Money::exact($card) }}</x-ui.button>
            @else
                <x-ui.button block>{{ $declined ? 'Оплатить ещё раз' : 'Оплатить '.Money::exact($card) }}</x-ui.button>
            @endif
        </form>
        @error('link')<div class="mt-2 text-center text-sm text-danger">{{ $message }}</div>@enderror
        @if ($failed)<div class="mt-2 text-center text-sm text-danger">Оплата сейчас недоступна, попробуйте через несколько минут</div>@endif
        @unless ($sbp)
            <div class="pay-methods mt-3">
                <span><x-ui.pay-mark name="sbp" class="h-4 w-auto"/>СБП</span>
                <span><x-ui.pay-mark name="sberpay" class="h-4 w-auto"/>SberPay</span>
                <span><x-ui.pay-mark name="card" class="h-4 w-auto"/>Карта</span>
            </div>
        @endunless
    @endif

    <div class="list mt-6">
        <div class="row"><span class="min-w-0 flex-1 text-ink-muted">Получатель</span><span class="text-right">{{ $self->name }}</span></div>
        @if ($mail && $link->state === PayLinkState::Paid)<div class="row"><span class="min-w-0 flex-1 text-ink-muted">Чек отправлен</span><span class="text-right">{{ $mail }}</span></div>@endif
    </div>

    <div class="mt-auto flex flex-col items-center gap-1 pt-8 text-center text-xs text-ink-dim">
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
