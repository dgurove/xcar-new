{{-- Акт об оказании услуг подбора к оплаченному счёту-договору (27.12.2026, `Documents\FeeActPdf`): тот же лист, что у счёта. --}}
@php
    use App\Support\Money;
    $pdf = $pdf ?? false;
    $fonts = resource_path('fonts/pdf');
    $p = $invoice->party;
    $logo = public_path('images/xcar-doc.png');
    $nb = fn (?string $s) => str_replace(['№ ', 'VIN '], ['№&nbsp;', 'VIN&nbsp;'], e((string) $s));
    $day = fn ($d) => $d->locale('ru')->isoFormat('D MMMM YYYY').' г.';
    $signer = fn ($party) => $party->kind === \App\Billing\PartyKind::Entrepreneur ? preg_replace('/^(ип|индивидуальный\s+предприниматель)\s+/iu', '', trim((string) $party->name)) : (string) $party->director;
@endphp
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>Акт {{ $invoice->actLabel() }}</title>
    <style>
        @include('billing.docs.sheet-css')
        .done { margin-top: 5mm; padding-bottom: 4mm; border-bottom: 1.5px solid #1d1d1b; }
        .sides { margin-top: 8mm; }
        .sides > tbody > tr > td, .sides > tr > td { width: 50%; padding-right: 8mm; }
        .sides .line { border-bottom: 1px solid #1d1d1b; height: 11mm; margin-bottom: 1mm; }
    </style>
</head>
<body>
    @if (is_file($logo))<img class="logo" src="{{ $pdf ? $logo : '/images/'.basename($logo) }}" alt="">@endif

    <h1>Акт об оказании услуг {!! $nb($invoice->actLabel()) !!} от {{ $day($invoice->actDate()) }}</h1>

    <table class="parties">
        <tr><td class="l">Исполнитель</td><td>{{ $self->name }}@if ($self->signed_by) в лице {{ $self->signed_by }}, действующего на основании {{ $self->director_basis ?: 'Устава' }}@endif{{ '' }}@if ($self->details()), {{ $self->details() }}@endif</td></tr>
        <tr><td class="l">Заказчик</td><td>{{ $p->title() }}@if ($p->invoiceDetails()), {{ $p->invoiceDetails() }}@endif</td></tr>
    </table>

    <div class="words">Исполнитель оказал, а Заказчик принял услуги по счёту-договору {!! $nb($invoice->label()) !!} от {{ $day($invoice->issued_at) }}</div>

    <table class="items">
        <tr><th class="n">№</th><th>Наименование</th><th class="r">Кол-во</th><th class="r">Ед.</th><th class="r">Цена, ₽</th><th class="r">Сумма, ₽</th></tr>
        @foreach ($invoice->charges as $i => $c)
            <tr><td class="n">{{ $i + 1 }}</td><td>{!! $nb($invoice->lineTitle($c)) !!}</td><td class="r">{{ \App\Support\Qty::format($c->qty, '.', ' ') }}</td><td class="r">усл.</td><td class="r">{{ $c->price === null ? '' : Money::nums($c->price, 2) }}</td><td class="r">{{ Money::nums($c->amount, 2) }}</td></tr>
        @endforeach
    </table>

    <table class="total">
        <tr class="main"><td>Итого:</td><td class="s">{{ Money::nums($invoice->total, 2) }} ₽</td></tr>
        <tr><td colspan="2">{{ $invoice->vatRate() ? $invoice->vatLabel().': '.Money::nums($invoice->vatAmount(), 2).' ₽' : 'Без НДС' }}</td></tr>
    </table>

    <div class="words"><b>{{ \App\Support\Words::money($invoice->total) }}</b></div>

    <div class="done">Услуги подбора ТС {!! $nb($invoice->feeCar()) !!}, оказаны полностью. Претензий у Заказчика нет.</div>

    <table class="sides"><tr>
        @foreach (['Исполнитель' => $self, 'Заказчик' => $p] as $role => $side)
            <td>
                <b>{{ $role }}</b><br>{{ $side->signerTitle() }}
                <div class="line"></div>
                {{ $signer($side) }}
            </td>
        @endforeach
    </tr></table>
</body>
</html>
