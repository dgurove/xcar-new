{{-- «Отдаём за» — сколько нам отдаёт покупатель с гаражом (`garage_cars.buyer_price`), одно поле на «Отдать → В гараж», принятие
     гаражного подтверждения супер-покупателя, «Передать…» и шторку в деньгах ТС, где цену вписывают потом (`required`). При отдаче
     необязательное (29.12.2026, владелец: «она зачастую неизвестна, пока не нашли покупателя»): пусто — цену назовут потом, ниже
     закупочной держатель не продаст (`Car::holderFloor`); закупочной нет — обязательное, иначе предела не будет. Под полем закупочная
     (нынешняя, та же, что в деньгах ТС) и цена продажи (Андрей: «нужно показывать, какая закупочная, может я её хочу вписать»), само ничего
     не подставляется. Только CRM. `sheet` — id шторки: ошибка и набранное чужой шторки сюда не попадают; ниже счёта клиенту — переспрос
     сервера, согласие `low_ok` ставит повтор. --}}
@props(['offer', 'id', 'sheet', 'cost' => null, 'value' => null, 'label' => 'Отдаём за, ₽', 'required' => false])
@php
    use App\Support\Money;
    $cost = (int) ($cost ?? $offer->floor_price);
    $asking = (int) $offer->asking_price;
    $required = $required || ! $cost;
    $hints = [];
    if ($cost > 0) $hints['Закупочная '.Money::nums($cost)] = $cost;
    if ($asking > $cost) $hints['Цена продажи '.Money::nums($asking)] = $asking;
@endphp
<div {{ $attributes->class('flex flex-col gap-1.5') }} data-put-scope>
    @if ($errors->has('low') && old('_sheet') === $sheet)
        <input type="hidden" name="low_ok" value="1">
    @endif
    <x-ui.field name="buyer_price" :label="$label" :value="$value" :id="$id" :sheet="$sheet" :required="$required" :placeholder="$required ? null : 'Необязательно'"/>
    <x-offer.price-hints :hints="$hints" field="buyer_price"/>
</div>
