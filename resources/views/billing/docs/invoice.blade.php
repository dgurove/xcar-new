{{-- Счёт на оплату (31.10.2026, по форме владельца — как счёт dgurov.com): логотип XCAR, банковский блок и QR справа от
     него, заголовок, Поставщик / Покупатель / Основание, таблица, итог, сумма прописью, условия, подпись — подряд, без
     пояснений и повторов: реквизиты продавца только в банковском блоке и в «Поставщике». Кеглей три: 7,5 подписи и шапка
     таблицы, 9 текст и итог (жирным), 14 заголовок. Та же разметка для PDF (dompdf:
     без flex и grid — таблицами, шрифты и логотип файлами) и для страницы печати. --}}
@php
    use App\Support\Money;
    $pdf = $pdf ?? false;
    $fonts = resource_path('fonts/pdf');
    $p = $invoice->party;
    // Реестр за месяц — одной строкой (владелец 08.10.2026), машины — в акте. Слова — как в прежних счетах страховым (архив
    // «СТОЯНКА», 05.11.2026): услуга за месяц на основании договора согласно акту, «Кол-во» — число ТС, цены нет.
    $registry = $invoice->isRegistry();
    $tow = $invoice->kind === \App\Billing\ChargeKind::Tow;
    // Строка и основание реестра — `Invoice::registryLine` / `basisText` (свои, если вписали шторкой «Текст счёта»).
    $lines = $registry ? collect([new \App\Billing\Charge(['title' => $invoice->registryLine(),
        'qty' => $invoice->registryVehicles()->count(), 'unit' => 'ts', 'price' => null, 'amount' => $invoice->charges->sum('amount')])]) : $invoice->charges;
    // Удержанное менеджером вознаграждение — зачёт в момент выставления: печатается и «к оплате».
    $offset = $invoice->payments->where('source', \App\Billing\PaymentSource::Offset)->sum('amount');
    $due = $invoice->total - $offset;
    // QR для приложения банка: реквизиты, сумма к оплате и назначение, по которому выписка найдёт счёт.
    $qr = \App\Billing\Documents\PaymentQr::text($invoice, $self);
    // Счёт сделки до «Отправить менеджеру» — без номера и без QR: на месте кода заглушка «QR сформируется после отправки».
    $qrPending = ! $qr && \App\Billing\Documents\PaymentQr::pending($invoice, $self);
    $bank = $self->bank_name && $self->account && $self->bik;
    // Логотип в документах — XCAR у всех продавцов (31.10.2026, владелец: Park — только на сайте). PNG, снятый с SVG шапки:
    // обрезку (`clip-path`) логотипа dompdf рисует криво.
    $logo = public_path('images/xcar-doc.png');
    // В шторке документов (?embed=1) — только лист: печать у шторки.
    $embed = ! $pdf && request()->boolean('embed');
    // Подбор счётом-договором (27.12.2026, `Actions\IssueFeeContract`): стороны и условия договора в самом счёте.
    $fee = $invoice->isFeeContract();
    $basis = match (true) {
        $fee => null,
        (bool) $invoice->vehicle => $invoice->vehicle->titleWithYear().($invoice->vehicle->vin ? ', VIN '.$invoice->vehicle->vin : '').($invoice->vehicle->ref ? ', '.$invoice->vehicle->ref : '').($invoice->vehicle->contract_no ? ', договор № '.$invoice->vehicle->contract_no : ''),
        $registry => $invoice->basisText(),
        // Сделка — «Оплата ТС Exeed LX» (19.11.2026, владелец: без «Сделка по предложению № …» и года).
        (bool) $invoice->deal?->offer => 'Оплата ТС '.$invoice->deal->offer->title(),
        default => null,
    };
    $nb = fn (?string $s) => str_replace(['№ ', 'VIN '], ['№&nbsp;', 'VIN&nbsp;'], e((string) $s));
@endphp
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>{{ $fee ? 'Счёт-договор' : 'Счёт' }} {{ $invoice->label() }}</title>
    <style>
        @include('billing.docs.sheet-css')
    </style>
</head>
<body>
    @unless ($pdf || $embed)<div class="print"><button type="button" onclick="window.print()">Печать</button></div>@endunless
    @if (is_file($logo))<img class="logo" src="{{ $pdf ? $logo : '/images/'.basename($logo) }}" alt="">@endif

    @if ($bank)
        <table><tr>
            <td>
                <table class="bank">
                    <tr><td colspan="2" rowspan="2">{{ $self->bank_name }}<small>Банк получателя</small></td><td class="k">БИК</td><td class="v">{{ $self->bik }}</td></tr>
                    <tr><td class="k">Корр. счёт</td><td class="v">{{ $self->corr_account }}</td></tr>
                    {{-- ИНН и КПП — своими ячейками; у ИП КПП нет — ИНН на обе. --}}
                    <tr>@if ($self->kpp)<td>ИНН {{ $self->inn }}</td><td>КПП {{ $self->kpp }}</td>@else<td colspan="2">ИНН {{ $self->inn }}</td>@endif<td class="k" rowspan="2">Расч. счёт</td><td class="v" rowspan="2">{{ $self->account }}</td></tr>
                    <tr><td colspan="2">{{ $self->name }}<small>Получатель</small></td></tr>
                </table>
            </td>
            @if ($qr)<td class="qr"><img src="{{ \App\Support\Qr::pngDataUri($qr, 8, 0) }}" alt=""></td>@endif
            @if ($qrPending)<td class="qr"><img src="{{ \App\Billing\Documents\PaymentQr::placeholder() }}" alt="QR сформируется после отправки"></td>@endif
        </tr></table>
    @endif

    <h1>{{ $fee ? 'Счёт-договор' : 'Счёт на оплату' }} {!! $nb($invoice->label()) !!} от {{ $invoice->issued_at->locale('ru')->isoFormat('D MMMM YYYY') }} г.</h1>

    <table class="parties">
        <tr><td class="l">{{ $fee ? 'Исполнитель' : 'Поставщик' }}</td><td>{{ $self->name }}@if ($fee && $self->signed_by) в лице {{ $self->signed_by }}, действующего на основании {{ $self->director_basis ?: 'Устава' }}@endif{{ '' }}@if ($self->details()), {{ $self->details() }}@endif</td></tr>
        <tr><td class="l">{{ $fee ? 'Заказчик' : 'Покупатель' }}</td><td>{{ $p->title() }}@if ($p->invoiceDetails()), {{ $p->invoiceDetails() }}@endif</td></tr>
        @if ($basis)<tr><td class="l">Основание</td><td>{!! $nb($basis) !!}</td></tr>@endif
    </table>

    <table class="items">
        <tr><th class="n">№</th><th>Наименование</th><th class="r">Кол-во</th><th class="r">Ед.</th><th class="r">Цена, ₽</th><th class="r">Сумма, ₽</th></tr>
        @foreach ($lines as $i => $c)
            <tr><td class="n">{{ $i + 1 }}</td><td>{!! $nb($registry ? $c->title : $invoice->lineTitle($c)) !!}</td><td class="r">{{ \App\Support\Qty::format($c->qty, '.', ' ') }}</td><td class="r">{{ $invoice->isFeeContract() ? 'усл.' : $c->unitLabel() }}</td><td class="r">{{ $c->price === null ? '' : Money::nums($c->price, 2) }}</td><td class="r">{{ Money::nums($c->amount, 2) }}</td></tr>
        @endforeach
    </table>

    {{-- Итог: одна главная строка — сколько платить; НДС и зачёт — обычными строками над ней. --}}
    <table class="total">
        @if ($invoice->vat_on_top)
            <tr><td>Итого без НДС:</td><td class="s">{{ Money::nums($invoice->net(), 2) }} ₽</td></tr>
            <tr><td>{{ $invoice->vatLabel() }}:</td><td class="s">{{ Money::nums($invoice->vatAmount(), 2) }} ₽</td></tr>
        @endif
        @if ($offset > 0)
            <tr><td>Итого:</td><td class="s">{{ Money::nums($invoice->total, 2) }} ₽</td></tr>
            <tr><td>Зачёт агентского вознаграждения:</td><td class="s">{{ Money::nums($offset, 2) }} ₽</td></tr>
        @endif
        <tr class="main"><td>{{ $offset > 0 || $invoice->vat_on_top ? 'Всего к оплате' : 'Итого к оплате' }}:</td><td class="s">{{ Money::nums($due, 2) }} ₽</td></tr>
        @unless ($invoice->vat_on_top)
            {{-- НДС на всю сумму, с суммой (20.11.2026, бухгалтер); без ставки — «Без НДС». --}}
            <tr><td colspan="2">{{ $invoice->vatRate() ? $invoice->vatLabel().': '.Money::nums($invoice->vatAmount(), 2).' ₽' : 'Без НДС' }}</td></tr>
        @endunless
    </table>

    <div class="words">Всего наименований {{ $lines->count() }}, на сумму {{ Money::nums($due, 2) }} руб.<br><b>{{ \App\Support\Words::money($due) }}</b></div>

    {{-- Условия — нумерованным списком обычным цветом, как в 1С (владелец 31.10.2026); назначение платежа остаётся: по нему
         выписка находит счёт. --}}
    @if ($fee)
        @include('billing.docs.fee-terms')
    @else
    <ol class="terms">
        @if ($invoice->due_at)<li>Оплатить до {{ $invoice->due_at->format('d.m.Y') }}</li>@endif
        @if ($invoice->notes)<li>{{ $invoice->notes }}</li>@endif
        <li>В назначении платежа обязательно указывать: {!! $nb(\App\Billing\Documents\PaymentQr::purpose($invoice)) !!}</li>
    </ol>
    @endif

    <table class="sign"><tr>
        <td><b>{{ $self->signerTitle() }}</b></td>
        <td><div class="line"></div></td>
        <td>{{ $self->director ?? '' }}</td>
    </tr></table>
</body>
</html>
