{{-- Акт об оказании услуг к оплаченному счёту-договору — строкой файла (27.12.2026, `Documents\FeeActPdf`). --}}
@props(['invoice'])
@if ($invoice->hasFeeAct())
    <x-deal.doc-row :href="(\App\Support\Surface::inCrm() ? '/work/money' : '/account').'/invoices/'.$invoice->id.'/fee-act'.$invoice->pdfStamp()" title="Акт об оказании услуг" :date="\App\Support\Ago::day($invoice->actDate())" name="akt.pdf" :file="\App\Billing\Documents\FeeActPdf::fileName($invoice)"/>
@endif
