{{-- Счёт-договор за подбор строкой файла (27.12.2026): номер и кому выставлен — под именем, «⋯» — выставить на другого, пока не платили. Одна на
     CRM и сделку менеджера. --}}
@props(['deal', 'invoice', 'href', 'download' => true])
@php $again = \App\Billing\Actions\IssueFeeContract::offered($invoice, auth()->user()); @endphp
<x-deal.doc-row :href="$href" title="Счёт-договор" name="schet.pdf" :download="$download" :file="'Счёт-договор '.$invoice->label().'.pdf'">
    <span class="whitespace-normal">{{ trim(($invoice->number ? $invoice->label().' на ' : '').$invoice->party?->shortTitle()) }}</span>
    <x-slot:acts>
        @if ($again)
            <x-ui.more :id="'fee-file-'.$invoice->id" label="Действия со счётом" class="more-pill--bare">
                <button type="button" class="menu-item is-next" data-controller="emit" data-action="emit#send" data-emit-event-param="fee-contract-{{ $invoice->id }}:open"><x-ui.icon name="person"/>Другой плательщик</button>
            </x-ui.more>
        @endif
    </x-slot:acts>
</x-deal.doc-row>
@if ($again)
    <x-deal.fee-contract :deal="$deal" :invoice="$invoice" again/>
@endif
