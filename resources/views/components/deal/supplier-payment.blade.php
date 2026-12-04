{{-- «Оплата поставщику» — всё, что уходит за машину, своим блоком рядом с «Продажей» (15.11.2026, владелец: «один блок „Продажа“,
     второй „Оплата поставщику“»; «Деньги» и «ДКП ПРАЙМ» были непонятны). Кому, сколько, оплачено ли и, пока не оплачено, назначение
     платежа полем для копирования (оно своё у каждой сделки). Реквизитов нет (16.11.2026, владелец: «в банке получателя выбираем —
     всё предзаполняется»; посмотреть — карточка вендора).
     - ПРАЙМ / Р.О.С. (платим мы): получатель и сумма из «Договора комиссии» (`deal_contracts.supplier_*`, `FillCommissionOwner`),
       иначе поставщик и `Deal::supplierCost`; не сходится с нашей суммой — строками «По договору комиссии» и «Закупочная в CRM» (красным) и кнопка «Закупочную как в договоре» (`TakeContractCost`, 04.12.2026); оплачено — `Deal::supplierPaid`
       (`supplier_paid_at`). Р.О.С. переводит сам — словом под получателем.
     - «Страховой напрямую»: платит покупатель, реквизитов нет — счёт страховой файлом (`SupplierInvoice::shown`), состояние как у
       менеджера (платёжка у нас, подтвердил поставщик).
     - ДКП собственника: «Оплата собственнику» — кому по ДКП и взаимозачёт.
     - Гараж «платит менеджер»: кто платит словом. --}}
@props(['deal'])
@php
    use App\Offers\DealScheme;
    use App\Support\Money;
    $offer = $deal->offer;
    // Платёжка поставщику прямо отсюда (16.11.2026, владелец: «прикрепление платёжки — в «Оплате поставщику» и в шаге сделки тоже,
    // без этого следующий шаг не продвинется»): та же шторка и тот же адрес, что «Приложить документ за менеджера» в шаге
    // (`PaymentProofController`, `pass=1` — шаг проходит); открыта, пока шаг оплаты ждёт документ. После — файлом PDF.
    $proofStage = $offer?->position(\App\Workflow\Track::Sale)?->stage;
    $proofReq = $deal->openRequirement;
    $proofOpen = auth()->user()?->canEditDeals() && $proofReq && $proofReq->asks === \App\Workflow\Asks::Document && $proofStage?->isPayStep()
        && $proofReq->stage_id === $proofStage->id && $deal->paysSupplierOn($proofStage);
    $proofFiles = $proofOpen ? $proofReq->getMedia('files') : collect();
    $proofSent = ! $proofOpen && \App\Offers\Documents\PaymentProofPdf::files($deal)->isNotEmpty();
    // Кто платит поставщику или собственнику — покупатель по договору (16.11.2026, вариант Б): свой, не плательщик счёта ПРАЙМ.
    $cb = $deal->contract?->buyer;
    $buyerWho = match (true) {
        ! $cb => 'покупатель',
        $cb->id === $deal->buyer_id => 'менеджер '.$cb->name,
        default => $cb->name,
    };
    $scheme = $deal->schemeOf();
    $contract = $deal->contract;
    $paid = $deal->supplierPaid();
    $paidState = $paid ? ['оплачено'.($deal->supplier_paid_at ? ' '.\App\Support\Ago::day($deal->supplier_paid_at) : ''), 'text-open'] : ['не оплачено', 'text-ink-muted'];
    $kind = match (true) {
        $deal->isGarageManager() => 'manager',
        $scheme === DealScheme::Insurer => 'insurer',
        $scheme === DealScheme::OwnerDkp => 'owner',
        $scheme->paysCar() || $deal->isCommission() => 'we',
        default => null,
    };
    if ($kind === 'we') {
        $price = $contract?->supplier_price;
        $ours = $deal->supplierCost();
        $amount = $price ?? $ours;
        $diff = $price !== null && $ours !== null ? $ours - $price : 0;
        $to = $contract?->supplier_requisites['name'] ?? $offer->vendor?->name ?? 'Поставщик';
        $basis = $contract?->commissioned() && $contract->commissionNo() ? 'договор комиссии № '.$contract->commissionNo() : null;
        $split = $price !== null && $diff !== 0;
        $managerCost = $deal->supplier_cost !== null && $deal->cost !== null && $amount !== null && (int) $deal->cost !== (int) $amount;
        $take = $split && auth()->user()?->canManageCrm() && \App\Offers\Actions\TakeContractCost::gap($deal) !== null;
    }
    if ($kind === 'insurer') {
        // Платёж страховой у Альфы (оплата до вывоза) подтверждает поставщик: пока ждём — что платёжка у нас.
        $insurerState = match (true) {
            $paid => ['оплачено', 'text-open'],
            \App\Workflow\Requirement::where('deal_id', $deal->id)->whereNotNull('done_at')->whereIn('answer->exit', \App\Offers\Documents\PaymentProofPdf::EXITS)->exists() => ['ждём подтверждения поставщика', 'text-ink-muted'],
            default => ['ждём документ об оплате', 'text-ink-muted'],
        };
        $bill = \App\Offers\SupplierInvoice::shown($offer)->first();
    }
    $sum = fn ($v) => $v === null ? 'уточним' : Money::rub((int) $v);
@endphp
@if ($kind)
    {{-- Поставщику или собственнику платит покупатель («страховой напрямую», ДКП) — карточки нет (16.11.2026, владелец: «блок не
         нужен, если поставщику платим не мы»): счёт и платёжка — в блоке «Поставщику» «Продажи» (`admin/deals/supplier-rows`). --}}
    @if (! in_array($kind, ['insurer', 'owner'], true))
    <x-ui.card :title="$kind === 'owner' ? 'Оплата владельцу' : 'Оплата поставщику'" {{ $attributes->class('sale-card') }}>
        @if ($kind === 'we' || $kind === 'insurer')
            <x-slot:actions>
                @php [$word, $tone] = $kind === 'we' ? $paidState : $insurerState; @endphp
                <span class="text-sm {{ $tone }}">{{ $word }}</span>
            </x-slot:actions>
        @endif
        <div class="flex flex-col gap-3">
            @if ($kind === 'we')
                <div>
                    <span class="block break-words">{{ $to }}</span>
                    @if ($scheme === DealScheme::Ros)<span class="block text-sm text-ink-muted">переводит Р.О.С.</span>@elseif ($basis && ! $split && ($paid || ! $contract?->supplier_purpose))<span class="block text-sm text-ink-muted">{{ $basis }}</span>@endif
                    @if ($amount !== null && ! $split)
                        <x-ui.copy-text class="nums mt-1 block w-fit pay-sum" :value="(string) $amount" done="Сумма в буфере">{{ Money::rub($amount) }}</x-ui.copy-text>
                    @endif
                </div>
                {{-- Договор комиссии и закупочная расходятся (04.12.2026, вариант В): обе суммы строками с подписью, наша красным,
                     ниже «Закупочную как в договоре» (`TakeContractCost`). Цена менеджера в сделке другая — тоже строкой. --}}
                @if ($split || $managerCost)
                    <div class="flex flex-col gap-2">
                        @if ($split)
                            <span class="sale-money-line"><span class="text-ink-muted">По договору комиссии</span><x-ui.copy-text class="nums" :value="(string) $price" done="Сумма в буфере">{{ Money::rub($price) }}</x-ui.copy-text></span>
                            <span class="sale-money-line"><span class="text-ink-muted">Закупочная в CRM</span><span class="nums text-danger">{{ Money::rub($ours) }}</span></span>
                        @endif
                        @if ($managerCost)
                            <span class="sale-money-line"><span class="text-ink-muted">Закупочная у менеджера</span><span class="nums">{{ Money::rub($deal->cost) }}</span></span>
                        @endif
                    </div>
                @endif
                @if ($take)
                    <form method="post" action="/work/deals/{{ $deal->id }}/contract-cost" class="contents">@csrf
                        <button type="submit" class="btn btn-s btn-quiet w-full" {{ \App\Offers\Warnings::html('Закупочная станет '.Money::rub($price).', как в договоре комиссии. Цена менеджера в сделке не изменится', 'Да, как в договоре') }}>Закупочную как в договоре</button>
                    </form>
                @endif
                @if (! $paid && $contract?->supplier_purpose)<x-ui.copy-field label="Назначение платежа" done="Назначение в буфере">{{ $contract->supplier_purpose }}</x-ui.copy-field>@endif
            @elseif ($kind === 'insurer')
                <div>
                    <span class="block">{{ $offer->vendor?->name ?? 'Страховая' }}</span>
                    <span class="block text-sm text-ink-muted">платит {{ $buyerWho }} напрямую</span>
                    <span class="nums mt-1 block pay-sum">{{ $deal->isDirect() && $deal->owner_price === null ? 'уточним' : Money::rub((int) $deal->supplierPayment()) }}</span>
                </div>
                @if ($bill || $proofOpen || $proofSent)
                    <div class="list">
                        @if ($bill)
                            <x-ui.doc :doc="\App\Support\Docs::media($bill)" class="row">
                                <x-ui.file-icon :name="$bill->file_name" :mime="$bill->mime_type" :bytes="$bill->size"/>
                                <span class="min-w-0 flex-1 truncate">Счёт поставщика <span class="text-ink-muted">от {{ \App\Support\Ago::day($bill->created_at) }}</span></span>
                                <x-ui.chevron/>
                            </x-ui.doc>
                        @endif
                        @include('admin.deals.supplier-payment-proof')
                    </div>
                @endif
            @elseif ($kind === 'owner')
                <div>
                    <span class="block break-words">{{ $scheme->payeeName($offer, $contract?->seller?->name) }}</span>
                    <span class="block text-sm text-ink-muted">платит {{ $buyerWho }} по ДКП</span>
                    <span class="nums mt-1 block pay-sum">{{ $sum($deal->supplierPayment()) }}</span>
                    @if ($deal->offset())<span class="block text-sm text-ink-muted">взаимозачёт со страховой −{{ Money::rub($deal->offset()) }}</span>@endif
                </div>
            @else
                <div>
                    <span class="block">{{ $offer->vendor?->name ?? 'Поставщик' }}</span>
                    <span class="block text-sm text-ink-muted">платит менеджер</span>
                    <span class="nums mt-1 block pay-sum">{{ $sum($deal->supplierCost()) }}</span>
                </div>
            @endif
        </div>
    </x-ui.card>
    @endif
@endif
