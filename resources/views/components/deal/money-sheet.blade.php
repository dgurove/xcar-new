{{-- Окно денег сделки, вариант Г (04.12.2026, владелец после путаницы Кати по Sitrak 536849 и Omoda 304778: «путают цену продажи и цену
     продажи с вознаграждением»; «„Всего“ вообще не должно редактироваться, это цена сделки, подтверждённая менеджеру, только если это не
     гараж»; «в гараже вознаграждение сверху приписывают: указывают 400 — это за подбор и за ТС, остальное вознаграждение могут указать,
     могут нет»). Сверху — кому платит покупатель (шторка `x-deal.scheme`), полоса «что кому» с подписью концов (`deal_money_controller`).
     Обычная сделка: «Всего» и закупочная — строками, вписывают вознаграждение (чип доли менеджера — подсказкой, само не встаёт); подбор
     — что осталось, делится «счёт | ссылка» (`x-deal.invoice-split plain`), наличные мимо счёта, НДС. Цены нет (отдали без цены) —
     «Всего» полем. Гараж с нашим счётом (`namesBuyer`: Совкомбанк, покупатель потом): вписывают «Счёт и договор (ТС + подбор)»,
     вознаграждение сверху — по желанию; «Всего» = счёт + вознаграждение (`DealController::money`, поле `invoice`). Запись — `PUT
     /work/deals/{id}/money`. --}}
@props(['deal', 'submit' => 'Сохранить', 'sheet' => null])
@php
    use App\Offers\DealContract;
    use App\Support\Money;
    $scheme = $deal->schemeOf();
    // Покупатель с гаражом (`forGarageBuyer`) — не он: его цену и расходы ведёт шторка `sale-price` (`SetGarageSalePrice`).
    $garage = $deal->namesBuyer() && $scheme->paysCar() && ! $deal->forGarageBuyer();
    $fee = ! $deal->isDirect() && ! $deal->isAuction();
    $contract = $deal->hasContract() && $scheme->paysCar() ? DealContract::for($deal) : null;
    $split = $contract && ! $garage && $deal->canSplitSelection();
    // Шторка, где окно стоит (`x-deal.money` или «Счёт невозможно сформировать»): её ошибки — наши, id полей — свои.
    $sheet ??= 'deal-money-'.$deal->id;
    $fid = $sheet.'-f';
    $cost = $deal->cost !== null ? (int) $deal->cost : null;
    $amount = $deal->amount !== null ? (int) $deal->amount : null;
    $cash = (int) $contract?->cash_part;
    $owner = $scheme->paysSelection() ? (int) $deal->ownerPrice() : null;
    $reward = old('commission', $deal->commission);
    // Гараж: счёт — цена минус вознаграждение и наличные; вознаграждение 0 — «не указано».
    $invoice = $garage && $amount !== null ? $amount - (int) $deal->commission - $cash : null;
    $rewardShown = $reward === null || $reward === '' || ($garage && (int) $reward === 0) ? null : Money::nums((int) Money::rubles((string) $reward));
    // Доля менеджера (`users.deal_share`) — чипом, не в поле (владелец: доля сама не встаёт).
    $hint = ! $garage && $fee ? $deal->defaultCommission() : null;
    $schemeEdit = ! $deal->isAuction() && $deal->moneyOpen() && count(\App\Offers\DealScheme::casesFor($deal->offer->vendor, $deal->offer)) > 1 && $deal->moneyEditable() && auth()->user()?->canEditDeals();
    $schemeWord = $deal->forGarageBuyer() ? 'через ПРАЙМ' : match ($scheme) {
        \App\Offers\DealScheme::Prime => 'через ПРАЙМ',
        \App\Offers\DealScheme::Ros => 'через Р.О.С.',
        \App\Offers\DealScheme::Insurer => 'страховой напрямую',
        \App\Offers\DealScheme::OwnerDkp => 'владельцу по ДКП',
    };
    $seller = $scheme->short();
    // Покупатель с гаражом: в счёт ПРАЙМ не идут и его расходы по машине (`Deal::holderNet`).
    $spent = $deal->forGarageBuyer() ? (int) round((float) $deal->garageCar?->extraSpent(\App\Garage\Payer::Manager)) : 0;
@endphp
<form method="post" action="/work/deals/{{ $deal->id }}/money" class="flex flex-col gap-4" data-controller="deal-money"
    data-deal-money-mode-value="{{ $garage ? 'garage' : ($owner !== null ? 'payee' : 'car') }}" data-deal-money-cost-value="{{ (int) $cost }}"
    data-deal-money-amount-value="{{ (int) $amount }}" data-deal-money-owner-value="{{ (int) $owner }}" data-deal-money-fee-value="{{ $fee ? 'true' : 'false' }}"
    data-deal-money-seller-value="{{ $seller }}" data-deal-money-spent-value="{{ $spent }}" data-deal-money-ros-value="{{ $deal->seller() === \App\Billing\Seller::Ros ? 'true' : 'false' }}" data-action="input->deal-money#paint change->deal-money#paint">
    @csrf @method('put')
    <input type="hidden" name="commission_was" value="{{ $deal->commission ?? '' }}">
    <div class="list">
        @if ($schemeEdit)
            <x-deal.sale-row label="Покупатель платит" :value="$schemeWord" data-controller="emit" data-action="emit#send" data-emit-event-param="scheme-{{ $deal->id }}:open"/>
        @else
            <div class="row sale-row"><span class="sale-row-label">Покупатель платит</span><span class="sale-row-value">{{ $schemeWord }}</span><x-ui.chevron-space/></div>
        @endif
        @if (! $garage && $amount !== null)
            <div class="row sale-row"><span class="sale-row-label">Всего, цена сделки</span><span class="sale-row-value nums font-semibold">{{ Money::rub($amount) }}</span><x-ui.chevron-space/></div>
        @endif
        @if ($owner !== null)
            <div class="row sale-row"><span class="sale-row-label">{{ $scheme === \App\Offers\DealScheme::OwnerDkp ? 'Собственнику' : 'Страховой' }}</span><span class="sale-row-value nums">{{ Money::rub($owner) }}</span><x-ui.chevron-space/></div>
        @elseif ($cost !== null)
            <div class="row sale-row"><span class="sale-row-label">Закупочная</span><span class="sale-row-value nums">{{ Money::rub($cost) }}</span><x-ui.chevron-space/></div>
        @endif
    </div>
    <div class="flex flex-col gap-3">
        @if (! $garage && $amount === null)
            <x-ui.field name="amount" label="Всего, цена сделки, ₽" :id="$fid.'-amount'" :sheet="$sheet" required/>
        @endif
        @if ($garage)
            <x-ui.field name="invoice" label="Счёт и договор (ТС + подбор), ₽" :value="$invoice !== null ? Money::nums($invoice) : null" :id="$fid.'-invoice'" :sheet="$sheet" digits required
                data-deal-money-target="invoice"/>
        @endif
        @if ($fee)
            <div class="flex flex-col gap-1.5">
                <x-ui.field name="commission" :label="$garage ? 'Вознаграждение сверху, ₽' : ($deal->forGarageBuyer() ? 'Вознаграждение покупателя, ₽' : 'Вознаграждение менеджеру, ₽')" :value="$rewardShown" :id="$fid.'-reward'" :sheet="$sheet" digits
                    :placeholder="$garage ? 'не указано' : 'не назначено'" data-deal-money-target="reward"/>
                @if ($hint !== null)
                    <div><button type="button" class="chip" data-action="deal-money#hint" data-deal-money-sum-param="{{ $hint }}">По доле {{ $deal->buyer?->deal_share }} %: {{ Money::nums($hint) }}</button></div>
                @endif
            </div>
        @endif
    </div>
    {{-- Полоса «что кому»: подписи концов — счёт (или подбор по ссылке) и вознаграждение / всего. --}}
    <div class="flex flex-col gap-1.5">
        <div class="money-ends text-sm"><span data-deal-money-target="left"></span><span data-deal-money-target="right"></span></div>
        <div class="money-scale" aria-hidden="true">
            <span class="money-scale-seg money-scale-seg--cost" data-deal-money-target="segCost"></span>
            <span class="money-scale-seg money-scale-seg--car" data-deal-money-target="segCar"></span>
            <span class="money-scale-seg money-scale-seg--link" data-deal-money-target="segLink"></span>
            <span class="money-scale-seg money-scale-seg--mgr" data-deal-money-target="segMgr"></span>
            <span class="money-scale-seg money-scale-seg--cash" data-deal-money-target="segCash"></span>
            <span class="money-scale-seg money-scale-seg--rest" data-deal-money-target="segRest"></span>
        </div>
    </div>
    {{-- Вознаграждение не вписано — делить нечего: поля счёта и ссылки прячутся (`deal_money_controller`), полоса — «Не поделено». --}}
    @if ($split)
        <div data-deal-money-target="split"><x-deal.invoice-split :deal="$deal" :id="$fid" plain/></div>
    @endif
    @if ($contract && ! $garage)
        <details class="cash-part" @if ($cash || $errors->has('cash_part')) open @endif>
            <summary class="text-accent-text">+ Наличными мимо счёта</summary>
            <x-ui.field name="cash_part" label="Наличными мимо счёта, ₽" :value="$cash ? Money::nums($cash) : null" :id="$fid.'-cash'" placeholder="0"/>
        </details>
    @endif
    @if ($contract && auth()->user()?->canEditDeals())
        <div class="flex items-center justify-between gap-3">
            <label class="text-sm text-ink-muted" for="{{ $fid }}-vat">НДС в договоре и счёте за ТС</label>
            <select id="{{ $fid }}-vat" name="vat_rate" class="field-input w-auto" form="{{ $fid }}-vat-form" onchange="this.form.requestSubmit()">
                @foreach (\App\Billing\Vat::RATES as $r)
                    <option value="{{ $r }}" @selected($contract->vatRate() === $r)>{{ \App\Billing\Vat::label($r) }}</option>
                @endforeach
            </select>
        </div>
        @if ($why = $contract->vatSource())<p class="-mt-2 text-right text-sm text-ink-muted">{{ $why }}</p>@endif
    @endif
    <x-ui.sheet-foot>{{ $submit }}</x-ui.sheet-foot>
</form>
@if ($contract && auth()->user()?->canEditDeals())
    <form method="post" action="/work/deals/{{ $deal->id }}/contract" id="{{ $fid }}-vat-form" data-sheet-clean hidden>
        @csrf @method('put')
    </form>
@endif
