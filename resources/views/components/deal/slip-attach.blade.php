{{-- «Приложить документ об оплате» за менеджера в CRM (04.12.2026, владелец: «приложить документ об оплате за менеджера… как договор»;
     `x-ui.photo-pdf`, `PaymentSlipController`): у заявки «Оплатил» (`payment`) — к ней, есть файл — «Приложить ещё» (одним PDF); у счёта
     без заявки (`invoice`) — заявка за него на остаток с этим документом. Серая «Приложить за менеджера» (тот же день, владелец:
     «так понятнее», «не зелёной, а серой»); `button` — свой класс кнопки, слот `trigger` — свой вид. --}}
@props(['invoice', 'payment' => null, 'prefix' => '', 'button' => null, 'label' => null, 'inputId' => null])
@php
    use App\Billing\Actions\AttachPaymentSlip;
    $p = $payment;
    $can = auth()->user()?->canEditDeals() && ($p ? AttachPaymentSlip::open($p) : AttachPaymentSlip::opensFor($invoice));
    $more = $p?->slip() !== null;
@endphp
@if ($can)
    <x-ui.photo-pdf :id="$prefix.'slip-'.$invoice->id.'-'.($p?->id ?? 'new')" :url="'/work/money/invoices/'.$invoice->id.'/slip'" :fields="$p ? ['payment' => (string) $p->id] : []"
        title="Документ об оплате" :input-id="$inputId" :name="'Документ об оплате '.($invoice->deal?->offer?->title() ?? '')" icon="attach" always
        :label="$label ?? ($more ? 'Приложить ещё' : 'Приложить за менеджера')"
        :button="$button ?? 'btn btn-s btn-quiet gap-2 w-full px-2'" {{ $attributes }}>
        @isset($trigger)<x-slot:trigger>{{ $trigger }}</x-slot:trigger>@endisset
    </x-ui.photo-pdf>
@endif
