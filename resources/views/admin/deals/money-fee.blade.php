{{-- Неоплаченный подбор в «Продаже» CRM (кусок `x-deal.money`): способ оплаты строкой с меню, под ней — его содержимое (27.12.2026, владелец).
     `i` — счёт подбора, `link`, `linkState`, `pdf`, `paidBy` — как у `admin.deals.money-bill`; `row` — своя строка ссылки (группа «Счёт и
     подбор»), там же наличные — общей кнопкой группы (`cash` false). --}}
@php
    use App\Billing\Actions\IssueFeeContract; use App\Support\Money;
    $me = auth()->user();
    $contract = $i->isFeeContract();
    $takes = ($cash ?? true) && $paidBy->contains('id', $i->id);
    $ways = IssueFeeContract::ways($i, $me, cash: $takes);
    // В группе «Счёт и подбор» отправка и напоминание — общими кнопками под строками.
    $group = isset($row);
    $feeWay = (int) old('fee_contract') === $i->id || $contract ? 'bill' : 'link';
    $nudge = $i->isShownToManager() && \App\Billing\Actions\NudgeInvoice::allows($i);
@endphp
<x-deal.pay-way :id="'fee-way-'.$i->id" label="Оплата подбора" :ways="$ways" :way="$feeWay">
    <x-slot:link>
        @if ($group)
            {!! $row !!}
        @elseif (! $i->isShownToManager())
            {{-- Ссылка — строкой, как документ (18.11.2026, владелец выбрал вариант В): под названием состояние, справа «Отправить ссылку». --}}
            <div class="list"><div class="row">
                <x-ui.row-icon name="link" tile/>
                <span class="min-w-0 flex-1"><span class="block">Ссылка на оплату</span><span class="row-sub">{{ $deal->awaitsSupplier() ? 'поставщик не согласовал' : 'не выставлена' }}@if ($i->paid > 0), на <span class="nums">{{ Money::rub($i->remaining()) }}</span>@endif</span></span>
                <x-deal.issue-button :deal="$deal" :invoice="$i" reward/>
            </div></div>
        @elseif ($link && $link->isOpen())
            {{-- Ссылка уже у менеджера — вместо «Отправить» лаймовая «🔔 Напомнить» (11.12.2026, владелец). --}}
            <div class="list">
                <x-ui.share-link variant="row" :url="$link->url()" title="Оплата по ссылке" :text="$link->message()" done="Ссылка на оплату в буфере" label="Ссылка на оплату" :sub="$linkState" :share="false">
                    @if ($nudge)
                        <x-slot:action><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications" pill/></x-slot:action>
                    @endif
                </x-ui.share-link>
            </div>
        @else
            <div class="list"><x-billing.pay-status :invoice="$i" staff/></div>
        @endif
    </x-slot:link>
    <x-slot:bill>
        @if ($contract)
            <div class="list">
                <x-deal.fee-contract-file :deal="$deal" :invoice="$i" :href="$pdf ?? \App\Http\Admin\MoneyController::url($i)" :download="(bool) $pdf"/>
                @if ($group)
                @elseif (! $i->isShownToManager())
                    <x-deal.send-row :deal="$deal" :action="'/work/deals/'.$deal->id.'/invoices/'.$i->id.'/show'"/>
                @elseif ($nudge)
                    <div class="send-under send-pair"><x-deal.nudge-sheet :deal="$deal" :invoice="$i" icon="notifications"/></div>
                @endif
            </div>
        @else
            <x-deal.fee-contract :deal="$deal" :invoice="$i" button="btn btn-accent btn-s w-full"/>
        @endif
    </x-slot:bill>
    <x-slot:cash>
        {{-- Шторка — дата и сумма, остаток платят по ссылке (`KeepPayLink` ставит её на остаток). --}}
        <button type="button" class="btn btn-quiet btn-s w-full" data-controller="emit" data-action="emit#send" data-emit-event-param="paid-{{ $i->id }}:open">Оплатили подбор наличными…</button>
    </x-slot:cash>
</x-deal.pay-way>
