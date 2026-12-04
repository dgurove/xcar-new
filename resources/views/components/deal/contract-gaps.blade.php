{{-- Чего договору не хватает с нашей стороны — строками «Продажи» (16.11.2026, владелец: «„Внести ПТС для договора“ и „Заполнить данные
     продавца“ в ходе сделки — как будто ждём это от менеджера»; «не продавец, а владелец»). Один источник — `DealContract::missing()`;
     покупатель — строкой `x-deal.buyer`, цена у ПРАЙМ и Р.О.С. — в шапке «Продажи» (`x-deal.money-sheet`). --}}
@props(['deal', 'priceRow' => false])
@php
    $missing = $deal->isActive() && $deal->hasContract() ? \App\Offers\DealContract::for($deal)->missing() : [];
    $page = '/offers/'.$deal->offer->number;
    // Что вписывается в шторке «Заполнить договор» (04.12.2026, `x-deal.contract-fill`) — строка открывает её, а не уводит на страницу.
    $here = $missing ? \App\Offers\ContractFill::here($deal, auth()->user(), $missing) : [];
    $fill = array_filter($here) ? 'deal-contract-gaps-'.$deal->id.':open' : null;
@endphp
{{-- Собственник по договору комиссии — своей строкой «Собственник» (`x-deal.owner`, 25.11.2026). --}}
@if (in_array('данные продавца', $missing, true) || (in_array('данные собственника', $missing, true) && ! \App\Offers\Actions\SetDealOwner::allows($deal)))
    @if (! empty($here['seller']))
        <x-deal.sale-row label="Владелец" value="нет данных" tone="danger" class="w-full text-left" data-controller="emit" data-action="emit#send" :data-emit-event-param="$fill"/>
    @else
        <x-deal.sale-row label="Владелец" value="нет данных" tone="danger" :href="$page.'?dkp=1#dkp'"/>
    @endif
@endif
@if (in_array('(Э)ПТС', $missing, true))
    @if (! empty($here['pts']))
        <x-deal.sale-row label="ПТС" value="не внесён" tone="danger" class="w-full text-left" data-controller="emit" data-action="emit#send" :data-emit-event-param="$fill"/>
    @else
        <x-deal.sale-row label="ПТС" value="не внесён" tone="danger" :href="$page.'#car-docs'"/>
    @endif
@endif
@if (in_array('цена', $missing, true) && ! $priceRow)
    @if (! empty($here['price']))
        <x-deal.sale-row label="Сумма договора" value="не указана" tone="danger" class="w-full text-left" data-controller="emit" data-action="emit#send" :data-emit-event-param="$fill"/>
    @else
        <x-deal.sale-row label="Сумма договора" value="не указана" tone="danger" :href="$page.'?dkp=1#dkp'"/>
    @endif
@endif
@if ($fill && \App\Offers\ContractFill::once($deal))
    <x-deal.contract-fill :deal="$deal"/>
@endif
