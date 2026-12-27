{{-- «По ссылке» у подбора, на который выставлен счёт-договор: кнопка сама отменяет его и открывает оплату менеджеру или отправляет
     ссылку ему в чат (`FeeContractController::link`, 27.12.2026). --}}
@props(['deal', 'invoice'])
@php
    $staff = \App\Support\Surface::inCrm();
    $sends = $invoice->isShownToManager() || (! $deal->awaitsSupplier() && ! $deal->rewardBlocks());
@endphp
<form method="post" action="{{ $staff ? '/work' : '' }}/deals/{{ $deal->id }}/invoices/{{ $invoice->id }}/fee-contract/link" @class(['list' => $staff, 'contents' => ! $staff])
    {!! \App\Offers\Warnings::html('Счёт-договор перестанет действовать', $staff ? 'Да, по ссылке' : 'Да, оплатить по ссылке') !!}>
    @csrf
    @if ($staff)
        <div class="row">
            <x-ui.row-icon name="link" tile/>
            <span class="min-w-0 flex-1">Ссылка на оплату</span>
            <button type="submit" class="btn btn-accent btn-xs shrink-0">{{ $sends ? 'Отправить ссылку' : 'Выбрать' }}</button>
        </div>
    @else
        <button type="submit" class="btn btn-accent btn-block">Оплатить</button>
    @endif
</form>
