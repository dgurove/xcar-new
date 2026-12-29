{{-- Деньги машины одной плашкой. Сверху главное число этапа: до продажи — закупочная (сотруднику нынешняя `Car::price`,
     менеджеру закреплённая при подтверждении `Car::managerPrice`, 16.10.2026), после продажи — прибыль (нам) или цена (ему), со счётом —
     сколько осталось отдать или ждём от покупателя, после расчёта — цена продажи. Ниже строки, из которых оно сложилось:
     расходы без оплаты поставщику (она и есть закупочная), у сотрудника — «Вложено». Вознаграждение менеджер видит только со
     счётом, как у сделок; выплат менеджеру нет (18.11.2026). --}}
@php
    use App\Support\Money;
    $unpaid = $current && $current->remaining() > 0;
    $claimed = $unpaid ? $current->claimed() : 0;
    $buyerPays = $car->invoice_to === 'buyer';
    $price = $car->priceFor($staff);
    $mine = $car->extraSpent(\App\Garage\Payer::Manager);
    $ours = $car->extraSpent(\App\Garage\Payer::Xcar);
    [$label, $value, $tone] = match (true) {
        ! $car->isSold() && $price => ['Закупочная', $price, ''],
        ! $car->isSold() => [$staff ? 'Вложено в ТС' : 'Расходы', $mine + $ours, ''],
        $unpaid && $buyerPays => ['Покупатель платит', $current->remaining(), $current->isOverdue() ? 'text-danger' : ''],
        $unpaid => [$staff ? 'Менеджер должен нам' : 'Отдать нам', $current->remaining(), $current->isOverdue() ? 'text-danger' : ''],
        $car->state === \App\Garage\CarState::Sold && $staff => ['Прибыль', $s['profit'], $s['profit'] < 0 ? 'text-danger' : ''],
        default => ['Продана за', $car->sold_price, ''],
    };
    $row = 'row justify-between';
@endphp
@if ($staff && ($buyerCar ?? false))
    {{-- Машина у покупателя с гаражом — сотруднику (20.10.2026): закупочная, его цена, его счёт и наша прибыль; расчёта с
         ним нет. --}}
    @php $hi = $holderInvoice; $pdf = (bool) $hi?->hasPdf(); @endphp
    <div class="list">
        @php $editable = $car->state !== \App\Garage\CarState::Settled && ! ($buyerPaid ?? false); @endphp
        {{-- Нажатие — «Отдаём за»: правим, пока он не платил; при отдаче не назвали (29.12.2026) — «Указать». --}}
        <{{ $editable ? 'button type=button data-controller=emit data-action=emit#send data-emit-event-param=buyer-price:open' : 'div' }} class="row w-full items-center gap-3 py-4 text-left">
            <span class="flex min-w-0 flex-1 flex-col items-start gap-1">
                <span class="text-sm text-ink-muted">Отдаём за</span>
                @if ($car->buyer_price !== null)
                    <span class="nums text-[32px] leading-none font-semibold">{{ Money::exact($car->buyer_price) }}</span>
                @else
                    <span @class(['text-accent-text' => $editable])>{{ $editable ? 'Указать' : 'не указано' }}</span>
                @endif
            </span>
            @if ($editable)<x-ui.chevron/>@endif
        </{{ $editable ? 'button' : 'div' }}>
    @if ($car->deal && $car->state !== \App\Garage\CarState::Settled)
        {{-- Цена продажи и вознаграждение покупателя (27.11.2026): счёт и договор его клиенту — цена минус его расходы и вознаграждение; «Отдаём за» — наш нижний предел. --}}
        <button type="button" class="row justify-between w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="sale-price:open">
            <span>Сумма сделки</span>
            <span class="flex items-center gap-2">@if ($car->deal->amount !== null)<span class="nums">{{ Money::rub($car->deal->salePrice()) }}</span>@else<span class="text-accent-text">Указать</span>@endif<x-ui.chevron/></span>
        </button>
    @elseif ($car->deal?->amount !== null)
        <div class="row justify-between"><span>Сумма сделки</span><span class="nums">{{ Money::rub($car->deal->salePrice()) }}</span></div>
    @endif
    @if ($car->deal?->commission !== null)
        <div class="row justify-between"><span>{{ $car->deal->rewardOnTop() ? 'Вознаграждение покупателя сверху' : 'Вознаграждение покупателя' }}</span><span class="nums">{{ Money::rub($car->deal->commission) }}</span></div>
    @endif
    @if (($holderNet = $car->deal?->holderNet()) !== null)
        {{-- По счёту ПРАЙМ — цена минус расходы покупателя и его вознаграждение (27.11.2026, `Deal::holderNet`); ниже нашего предела — меткой (29.12.2026). --}}
        @php $under = ($floor = $car->holderFloor()) && $holderNet < $floor ? ['tone' => 'loss', 'diff' => $holderNet - $floor] : null; @endphp
        <div class="row justify-between"><span class="flex flex-wrap items-baseline gap-x-1.5"><span class="whitespace-nowrap">По счёту ПРАЙМ</span><x-offer.margin class="ml-0!" :m="$under" :below="$car->buyer_price !== null ? 'Ниже «Отдаём за»' : 'Ниже закупочной'"/></span><span class="nums font-semibold">{{ Money::rub($holderNet) }}</span></div>
    @endif
        @if ($price)<div class="{{ $row }}"><span>Закупочная</span><span class="nums">{{ Money::rub($price) }}</span></div>@endif
        @if ($ours > 0)<div class="{{ $row }}"><span>Наши расходы</span><span class="nums">{{ Money::exact($ours) }}</span></div>@endif
        @if ($s['profit'] !== null)<div class="{{ $row }}"><span>Прибыль</span><span class="nums {{ $s['profit'] < 0 ? 'text-danger' : '' }}">{{ Money::exact($s['profit']) }}</span></div>@endif
        @if ($mine > 0)<div class="{{ $row }}"><span>Расходы покупателя</span><span class="nums">{{ Money::exact($mine) }}</span></div>@endif
        @if ($hi)
            <{{ $pdf ? 'a' : 'div' }} @if ($pdf) href="{{ \App\Support\Surface::Crm->url(\App\Http\Admin\MoneyController::url($hi)) }}" data-turbo="false" @endif class="{{ $row }}">
                <span class="min-w-0"><span class="block">Счёт {{ $hi->label() }}</span><span class="row-sub">{{ $hi->state->label() }}@if ($hi->remaining() > 0), осталось {{ Money::rub($hi->remaining()) }}@endif</span></span>
            </{{ $pdf ? 'a' : 'div' }}>
        @elseif ($car->deal && ($when = $car->deal->invoiceNotYet()))
            <div class="{{ $row }}"><span>Счёт</span><span class="text-ink-muted">{{ $when }}</span></div>
        @endif
    </div>
@else
<div class="list">
    <div class="row flex-col items-start gap-1 py-4">
        <span class="text-sm text-ink-muted">{{ $label }}</span>
        <span class="nums text-[32px] leading-none font-semibold {{ $tone }}">{{ Money::exact($value) }}</span>
        @if ($claimed > 0)<span class="mt-1 text-sm text-urgent">Сообщили об оплате {{ Money::exact($claimed) }}, ждём подтверждения</span>@endif
    </div>
    @if ($unpaid)
        {{-- «Оплатить» в плашке (`GarageView`) — шторка оплаты со ссылкой: «Новую ссылку» здесь второй раз не даём (19.11.2026). --}}
        <x-billing.pay-status compact :invoice="$current" :staff="$staff" :create="$staff ? null : '/garage/cars/'.$car->offer->number.'/links'" :cancel="$staff ? null : '/garage/cars/'.$car->offer->number.'/links'"
            :renew="! collect($buttons ?? [])->contains(fn ($b) => ($b[1] ?? null) === 'pay')"/>
    @endif

    {{-- После продажи — за сколько взяли и за сколько продали рядом. --}}
    @if ($car->isSold() && $price)
        <div class="{{ $row }}"><span>Закупочная</span><span class="nums">{{ Money::rub($price) }}</span></div>
    @endif
    @if ($car->isSold() && $label !== 'Продана за')
        <div class="{{ $row }}"><span>Продана за</span><span class="nums">{{ Money::rub($car->sold_price) }}</span></div>
    @endif
    @if ($car->deal?->buyerLater() && $car->deal->isActive() && ! $car->isSold() && ! \App\Support\Surface::inCrm())
        {{-- Покупатель и цена потом (03.12.2026, владелец: «должна быть возможность ввести цену продажи»): строкой, нажатие — шторка
             «Цена продажи» (`SetGarageSalePrice`); вознаграждение назначаем мы. В CRM цена — в «Продаже» сделки, здесь не повторяется. --}}
        @php $priceOpen = $car->deal->moneyEditable(); @endphp
        <{{ $priceOpen ? 'button type=button data-controller=emit data-action=emit#send data-emit-event-param=sale-price:open' : 'div' }} class="{{ $row }} w-full text-left">
            <span>Сумма сделки</span>
            <span class="flex items-center gap-2">@if ($car->deal->amount !== null)<span class="nums">{{ Money::rub($car->deal->salePrice()) }}</span>@elseif ($priceOpen)<span class="text-accent-text">Указать</span>@else<span class="text-ink-muted">укажем мы: по счёту заявлена оплата</span>@endif @if ($priceOpen)<x-ui.chevron/>@endif</span>
        </{{ $priceOpen ? 'button' : 'div' }}>
    @endif
    @if (! $car->isSold())
        {{-- Под ценой — расходы: платил менеджер и платили мы отдельными строками. Без цены главное число и есть
             расходы — строки повторили бы его, остаётся только разбивка у сотрудника. --}}
        @if ($price || $ours > 0)
            @if ($mine > 0)<div class="{{ $row }}"><span>{{ $staff ? 'Расходы менеджера' : 'Ваши расходы' }}</span><span class="nums">{{ Money::exact($mine) }}</span></div>@endif
            @if ($ours > 0)<div class="{{ $row }}"><span>{{ $staff ? 'Наши расходы' : 'Платили мы' }}</span><span class="nums">{{ Money::exact($ours) }}</span></div>@endif
        @endif
        @if ($staff && $price && $mine + $ours > 0)
            <div class="{{ $row }}"><span>Вложено</span><span class="nums">{{ Money::exact($price + $mine + $ours) }}</span></div>
        @endif
    @elseif ($staff)
        <div class="{{ $row }}"><span>Вложено</span><span class="nums">{{ Money::exact($s['invested']) }}</span></div>
    @else
        @if ($mine > 0)<div class="{{ $row }}"><span>Ваши расходы</span><span class="nums">{{ Money::exact($mine) }}</span></div>@endif
    @endif
    {{-- Совкомбанк после «Продаю» (12.11.2026): те же строки, что были в шторке, — вознаграждение, к оплате, пришло, остаток. --}}
    @if ($car->isSold() && $car->settledByDeal() && ($staff || ! $car->deal->hidesCost() || $car->deal->commission !== null))
        @include('garage.cars.sell-split', ['deal' => $car->deal, 'sale' => null])
    @endif
    @if ($car->isSold() && $invoice && $car->manager)
        <div class="{{ $row }}"><span>Вознаграждение</span><span class="nums">{{ Money::rub($s['fee']) }}</span></div>
    @endif
    @if ($staff && $car->isSold() && $label !== 'Прибыль')
        <div class="{{ $row }}"><span>Нам остаётся</span><span class="nums {{ $s['ours'] < 0 ? 'text-danger' : '' }}">{{ Money::exact($s['ours']) }}</span></div>
    @endif
    @if ($car->buyer_name || $car->buyer_phone)
        <div class="{{ $row }}"><span class="shrink-0">Покупатель</span><span class="min-w-0 text-right"><span class="block break-words">{{ $car->buyer_name }}</span>@if ($car->buyer_phone)<x-ui.tel :value="$car->buyer_phone" class="block"/>@endif</span></div>
    @endif
    @if ($invoice)
        @php $pdf = (bool) $invoice?->hasPdf(); @endphp
        <{{ $pdf ? 'a' : 'div' }} @if ($pdf) href="/garage/cars/{{ $car->offer->number }}/invoice/pdf" data-doc="pdf" data-doc-name="Счёт {{ $invoice?->label() }}" @endif class="{{ $row }}">
            <span class="min-w-0">
                <span class="block">{{ $invoice->isDocument() ? ($invoice->isFeeContract() ? 'Счёт-договор ' : 'Счёт ').$invoice->label() : \App\Billing\PayOffer::name($invoice) }}@if ($buyerPays && $invoice->isDocument()) <span class="text-ink-muted">{{ $invoice->party?->name }}</span>@endif</span>
                <span class="row-sub">{{ $invoice->state->label() }}@if ($invoice->remaining() > 0), до {{ \App\Support\Ago::html($invoice->due_at, words: false) }}@endif</span>
            </span>
            @if ($pdf)<span class="flex shrink-0 items-center gap-1 text-accent-text"><x-ui.icon name="document" class="size-4"/>PDF</span>@endif
        </{{ $pdf ? 'a' : 'div' }}>
    @endif
</div>
@endif
