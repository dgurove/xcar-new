{{-- Сделка через поставщика (30.11.2026, `SellToOutsideBuyer`): покупатель, которого назвал поставщик, или покупатель аукциона —
     физлицо или организация, телефон; сумма — договора комиссии (закупочная), без вознаграждения и подбора. Дальше обычный путь сделки: счёт и ДКП ПРАЙМ, оплата, договор, расчёт с
     поставщиком; паспорт или реквизиты вносим потом в «Покупатель». Шторку открывает кнопка рядом (`sheet#open`, `aria-controls`). --}}
@props(['offer', 'via' => 'supplier', 'id'])
@php
    $n = $offer->number;
    $kind = old('buyer_kind', 'person');
@endphp
<x-ui.sheet :id="$id" :title="$via === 'auction' ? 'Продана на аукционе' : 'Покупатель от поставщика'" :open="old('_sheet') === $id">
    <form method="post" action="/offers/{{ $n }}/outside-buyer" class="flex flex-col gap-4" data-controller="reveal">
        @csrf
        <input type="hidden" name="_sheet" value="{{ $id }}">
        <input type="hidden" name="via" value="{{ $via }}">
        <x-ui.segment name="buyer_kind" :options="['person' => 'Физ. лицо', 'company' => 'Юр. лицо']" :value="$kind" pick/>
        <div class="contents" data-reveal-target="pane" data-reveal-key="person" @if ($kind !== 'person') hidden @endif>
            <div class="fields fields-stack">
                <x-ui.field name="buyer_name" :id="$id.'-person'" label="ФИО покупателя" :value="$kind === 'person' ? old('buyer_name') : null"/>
                <x-ui.field name="buyer_phone" :id="$id.'-phone'" label="Телефон" type="tel" :value="old('buyer_phone')"/>
            </div>
        </div>
        <div class="contents" data-reveal-target="pane" data-reveal-key="company" @if ($kind !== 'company') hidden @endif>
            <div class="fields fields-stack">
                <x-ui.field name="buyer_name" :id="$id.'-company'" label="Организация" :value="$kind === 'company' ? old('buyer_name') : null"/>
                <x-ui.field name="buyer_inn" :id="$id.'-inn'" label="ИНН" :value="old('buyer_inn')"/>
            </div>
        </div>
        @if ($offer->floor_price)
            <p class="text-sm text-ink-muted">Счёт и договор — на сумму договора комиссии, {{ \App\Support\Money::rub($offer->floor_price) }}</p>
        @endif
        @error('offer')<p class="field-error">{{ $message }}</p>@enderror
        <x-ui.sheet-foot>Оформить сделку</x-ui.sheet-foot>
    </form>
</x-ui.sheet>
