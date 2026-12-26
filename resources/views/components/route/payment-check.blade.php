{{-- Шаг оплаты, когда проверяем мы (07.12.2026, владелец выбрал вариант Б; `Offers\PaymentCheck`): кто и сколько сообщил оплатить и
     куда, документ об оплате, «Поступила» / «Не поступила»; ниже серым — подбор, если он ещё не оплачен, и город подписания строкой.
     Счёт за ТС, ссылка, «Оплатили наличными?», чипы города — не здесь: проверка без мусора. --}}
@props(['payment', 'deal', 'position'])
@php
    use App\Billing\{ChargeKind, InvoiceState, PaymentSource};
    use App\Support\{Ago, Money};
    $invoice = $payment->invoice;
    $ours = $invoice->claims->filter(fn ($p) => $p->setRelation('invoice', $invoice)->staffChecks());
    $cash = $ours->every(fn ($p) => $p->source === PaymentSource::Cash);
    $where = $cash ? 'наличными' : 'на '.$invoice->seller->short();
    $prefix = 'check-'.$position->id.'-';
    $file = $payment->slip();
    // Подбор ссылкой или счётом ещё не оплачен — отдельный долг менеджера, этот шаг его не ждёт (сделку без него не закрыть — `Billing\FeeGate`) (`Deal::payStepPaid`): строкой без кнопок.
    $fee = $deal->invoices()->where('kind', ChargeKind::Selection)->where('state', InvoiceState::Issued)->get()->first(fn ($i) => $i->remaining() > 0);
    $stage = $position->stage;
@endphp
<x-route.task-row icon="person" static>
    {{ $invoice->party?->name ?? $deal->buyer?->name }}
    <x-slot:sub>{{ Money::rub($ours->sum('amount')) }} {{ $where }}, сообщил {{ Ago::day($payment->created_at) }}</x-slot:sub>
</x-route.task-row>
@if ($file)
    <x-deal.slip-row :payment="$payment" :href="\App\Support\Docs::media($file)['url']" :prefix="$prefix"/>
@endif
<x-deal.claim-acts :payment="$payment" :prefix="$prefix"/>
@if ($fee)
    <x-route.task-row icon="link" static>
        Подбор {{ Money::rub($fee->remaining()) }} {{ $fee->isDocument() ? 'счётом' : 'ссылкой' }}
        <x-slot:sub>не оплачен{{ $fee->due_at ? ', до '.Ago::day($fee->due_at) : '' }}</x-slot:sub>
    </x-route.task-row>
@endif
@if (! $deal->contractSigned() && (\App\Offers\Signing::routeBooks($stage) || $deal->needsSigningCity($stage)))
    <x-deal.signing-city :deal="$deal" :action="'/work/deals/'.$deal->id.'/signing-city'" search="/reference/settlements" class="signing-city--step mt-3"/>
@endif
