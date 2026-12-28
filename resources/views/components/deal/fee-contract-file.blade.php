{{-- Счёт-договор за подбор (27.12.2026): плательщик своей строкой, как «Покупатель» у договора, — нажатие меняет его, пока не платили, и файл с
     номером (28.12.2026: имя плательщика под файлом шло в три строки рядом со «Скачать»). Одна на CRM и сделку менеджера. --}}
@props(['deal', 'invoice', 'href', 'download' => true])
@php
    $again = \App\Billing\Actions\IssueFeeContract::offered($invoice, auth()->user());
    $payer = $invoice->party;
@endphp
@if ($payer)
    @php ob_start(); @endphp
        <x-ui.row-icon :name="$payer->kind->icon()"/>
        <span class="min-w-0 flex-1"><span class="block">Плательщик</span><span class="row-sub block">{{ $payer->shortTitle() }}</span></span>
        @if ($again)<x-ui.chevron/>@endif
    @php $line = trim(ob_get_clean()); @endphp
    @if ($again)
        <button type="button" class="row w-full text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="fee-contract-{{ $invoice->id }}:open" aria-haspopup="dialog">{!! $line !!}</button>
    @else
        <div class="row">{!! $line !!}</div>
    @endif
@endif
<x-deal.doc-row :href="$href" title="Счёт-договор" name="schet.pdf" :download="$download" :file="'Счёт-договор '.$invoice->label().'.pdf'">
    @if ($invoice->number)<span>{{ $invoice->label() }}</span>@endif
</x-deal.doc-row>
@if ($again)
    <x-deal.fee-contract :deal="$deal" :invoice="$invoice" again/>
@endif
