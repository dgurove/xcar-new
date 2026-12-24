{{-- Своё подтверждение, когда подтверждать уже нельзя: цена (или «В гараж») и что с ним. Принятое ведёт в сделку,
     гаражное — в гараж; ждёт решения — «Изменить» (`x-offer.bid-revise`). --}}
@props(['offer', 'bid'])
<x-offer.counter-card :bid="$bid" class="mb-3 w-full"/>
<x-offer.reprice-ask :bid="$bid" class="mb-3 w-full"/>
@php $deal = $bid->state === \App\Offers\BidState::Accepted ? \App\Offers\Deal::where('bid_id', $bid->id)->live()->latest('id')->first() : null; @endphp
@if ($deal)
    <a href="{{ $deal->href() }}" {{ $attributes->class('flex items-center gap-3') }}>
@else
    <div {{ $attributes->class('flex items-center gap-3') }}>
@endif
    <span class="min-w-0 flex-1">
        <span class="block text-sm text-ink-muted">Ваше подтверждение</span>
        <span class="nums block font-semibold">{{ $bid->isGarage() ? 'В гараж' : \App\Support\Money::rub($bid->amount) }}</span>
    </span>
    @php
        $zoneMine = ! $deal && ! $bid->isGarage() && $bid->amount ? $offer->bidZone($bid->amount) : 'ok';
        $lowMine = $zoneMine === 'low';
    @endphp
    <span class="text-right text-sm {{ $deal ? 'text-accent-text' : 'text-ink-muted' }}">{{ $deal ? ($deal->isGarage() ? 'В гараже' : 'Сделка') : 'Ждёт решения' }}@if ($lowMine)<span class="block text-warn">Нужно согласование с поставщиком</span>@elseif ($zoneMine === 'high')<span class="block text-danger">Больше чем вдвое выше цены, проверить сумму</span>@endif</span>
@if ($deal)</a>@else</div>@endif
{{-- Ждёт решения — «Изменить» (22.11.2026, владелец): цена и «Для покупателя» ↔ «В гараж», та же шторка, что у админа.
     Согласился на нашу цену (`Bid::agreed`) — уже не меняет. --}}
@if (! $deal && ! $bid->agreed() && $bid->state === \App\Offers\BidState::Active && in_array($bid->kind, [\App\Offers\BidKind::Buyer, \App\Offers\BidKind::Garage], true))
    <button type="button" class="btn btn-quiet btn-s mt-2 w-full" data-controller="emit" data-action="emit#send" data-emit-event-param="bid-revise-{{ $bid->id }}:open">Изменить</button>
    <x-offer.bid-revise :bid="$bid" :offer="$offer" :event="'bid-revise-'.$bid->id"/>
@endif
