{{-- «Наличными» в шторке оплаты (`x-deal.pay-row`): сколько и когда, кнопка — низом шторки. Одна на менеджера («Отдал наличными») и CRM
     («Записать»); `fields` — чем форма отличается (способ, счёт). --}}
@props(['id', 'action', 'left', 'fields' => [], 'date' => 'Когда отдали', 'done' => 'Отдал наличными'])
@php $here = ($errors ?? null)?->any() && old('_sheet') === $id; @endphp
<form method="post" action="{{ $action }}" data-ready>
    @csrf
    @foreach ($fields as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <div class="fields fields-pair">
        <x-ui.field name="amount" :id="$id.'-cash-amount'" label="Сумма, ₽" :value="$here ? old('amount') : \App\Support\Money::nums($left, fmod($left, 1) ? 2 : 0)" data-rule="filled" data-digits-decimals-value="2"/>
        <x-ui.field name="paid_at" :id="$id.'-cash-date'" :label="$date" type="date" :value="now()->toDateString()" max="{{ now()->toDateString() }}"/>
    </div>
    <x-ui.sheet-foot>{{ $done }}</x-ui.sheet-foot>
</form>
