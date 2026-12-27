{{-- Счёт сделки шторкой (19.10.2026, владелец: «менеджер путает страницу оплаты счёта и страницу сделки — объединить»):
     то, что жило на отдельном расчёте «Оплат», — строки счёта, итог с НДС, оплаты с платёжками, остаток, PDF и ссылка на
     оплату. Открывается строкой счёта в «Расчёте» и в задаче; `?invoice={id}` — сразу открыта. --}}
@php
    use App\Support\Money;
    use App\Billing\InvoiceState;
    $i = $invoice;
@endphp
<x-ui.sheet :id="'invoice-'.$i->id" :title="$i->isDocument() ? ($i->isFeeContract() ? 'Счёт-договор ' : 'Счёт ').$i->label().' от '.\App\Support\Ago::day($i->issued_at) : \App\Billing\PayOffer::name($i)" :open="(int) request('invoice') === $i->id">
    <div class="list">
        {{-- Кто платит — только у счёта-документа: у комиссии плательщика нет (18.11.2026). --}}
        @if ($i->isDocument() && $i->party_id !== auth()->user()->party_id)
            <div class="row"><span class="shrink-0 text-ink-muted">Платит</span><span class="min-w-0 flex-1 break-words text-right">{{ $i->party?->title() }}</span></div>
        @endif
        @foreach ($i->charges as $c)
            <div class="row"><span class="min-w-0 flex-1 text-ink-muted">{{ $c->title }}</span><span class="nums shrink-0">{{ Money::rub($c->amount) }}</span></div>
        @endforeach
        <div class="row">
            <span class="min-w-0 flex-1">Итого@if ($i->vatRate())<span class="row-sub">{{ mb_lcfirst($i->vatLabel()) }} {{ Money::rub($i->vatAmount()) }}</span>@endif</span>
            <span class="nums shrink-0 font-semibold">{{ Money::rub($i->total) }}</span>
        </div>
        @foreach ($i->allPayments as $p)
            <x-money.payment :payment="$p" :slip="'/account/money/invoices/'.$i->id.'/payments/'.$p->id.'/slip'"/>
        @endforeach
        @if ($i->state === InvoiceState::Issued && $i->paid > 0 && $i->remaining() > 0)
            <div class="row"><span class="min-w-0 flex-1">Остаток</span><span class="nums shrink-0 font-semibold">{{ Money::rub($i->remaining()) }}</span></div>
        @endif
        {{-- PDF — строкой файла под строкой счёта (`x-billing.pdf-button`), здесь второй раз не нужен (15.11.2026). --}}
    </div>
    @if ($i->state === InvoiceState::Issued && ($i->openLink() || \App\Billing\Acquiring\PayLink::eligible($i)))
        <div class="list mt-4"><x-billing.pay-status :invoice="$i" compact/></div>
    @endif
</x-ui.sheet>
