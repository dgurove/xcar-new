{{-- Шторки действий машины — одни у окна и страницы: их открывают пункты меню (`admin.car.actions`) и кнопки плашек
     событием «имя:open». Шторки гаража — в карточке «Гараж» (`garage.cars.sheets`). --}}
@if ($resale || ($admin && $offer->onAuction()))<x-offer.resale-sheet :offer="$offer"/>@endif
@if ($dealing && $offer->state === \App\Offers\OfferState::Sold && $offer->deal?->isActive())<x-deal.declined-sheet :deal="$offer->deal"/>@endif
@if ($dealing && \App\Offers\Actions\MarkSoldDeal::allows($offer->deal))<x-deal.sold-sheet :deal="$offer->deal"/>@endif
@if (($closedDeal = $offer->lastDeal) && \App\Offers\Actions\ReopenDeal::allows($closedDeal, auth()->user()))<x-deal.reopen-sheet :deal="$closedDeal"/>@endif
@if ($car->sellsAtAuction())<x-offer.auction-sale-sheet :offer="$offer"/>@endif
@if ($publishItems && ! $publishButton)
    @if ($admin)<x-offer.urgent-sheet :offer="$offer"/>@endif
    <x-offer.day-sheet :offer="$offer"/>
@endif
@if ($admin && ($intake ?? false) && \App\Offers\Actions\MakeUrgent::allows($offer))<x-offer.urgent-sheet :offer="$offer" open/>@endif
@if ($askMenu && $managers->isNotEmpty())<x-offer.estimate-ask :offer="$offer" :managers="$managers"/>@endif
@if ($giveMenu)<x-offer.give-sheet :offer="$offer"/>@endif
{{-- «Отказ от сделки…» (03.12.2026, `RefuseDeal`): шторка и «Отдать другому менеджеру» из неё (у сделки «Отдать…» в меню нет). --}}
@if ($refuse ?? false)
    <x-offer.refuse-sheet :offer="$offer"/>
    @unless ($giveMenu)<x-offer.give-sheet :offer="$offer"/>@endunless
@endif
@if ($toAuction ?? false)<x-offer.to-auction-sheet :offer="$offer"/>@endif
@if ($undoAuction ?? false)<x-offer.undo-auction-sheet :offer="$offer"/>@endif
@if ($handGarage ?? false)<x-garage.hand-over-sheet :offer="$offer" :car="$car->garageCar"/>@endif
@if ($admin && \App\Offers\Actions\PublishDeal::allows($offer))<x-offer.deal-publish-sheet :offer="$offer"/>@endif
@if ($publishButton)@include('admin.offers.publish-sheet-slot')@endif
