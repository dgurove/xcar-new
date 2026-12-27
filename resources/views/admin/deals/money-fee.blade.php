{{-- Неоплаченный подбор в «Продаже» CRM (кусок `x-deal.money`): способ оплаты переключателем, под ним — его содержимое (27.12.2026, владелец).
     `i` — счёт подбора, `link`, `linkState`, `pdf`, `paidBy` — как у `admin.deals.money-bill`; `row` — своя строка ссылки (группа «Счёт и
     подбор»), там же наличные — общей кнопкой группы (`cash` false). --}}
@php
    use App\Billing\Actions\IssueFeeContract; use App\Support\Money;
    $me = auth()->user();
    $contract = $i->isFeeContract();
    $takes = ($cash ?? true) && $paidBy->contains('id', $i->id);
    $ways = IssueFeeContract::ways($i, $me, $takes);
    $nudge = $i->isShownToManager() && \App\Billing\Actions\NudgeInvoice::allows($i);
@endphp
<x-deal.fee-ways :invoice="$i" :ways="$ways">
    <x-slot:link>
        @if ($contract)
            <x-deal.fee-to-link :deal="$deal" :invoice="$i"/>
        @elseif (isset($row))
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
                <x-deal.doc-row :href="$pdf ?? \App\Http\Admin\MoneyController::url($i)" :title="trim('Счёт-договор '.($i->number ? $i->label() : ''))" name="schet.pdf" :download="(bool) $pdf"><span>{{ $i->party?->shortTitle() }}</span></x-deal.doc-row>
                @if (! $i->isShownToManager())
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
        <button type="button" class="btn btn-quiet btn-s w-full" data-controller="emit" data-action="emit#send" data-emit-event-param="paid-{{ $i->id }}:open">Оплатили наличными…</button>
    </x-slot:cash>
</x-deal.fee-ways>
