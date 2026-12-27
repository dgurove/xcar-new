{{-- Письма о вывозе у машины без сделки глазами модератора (27.12.2026): дорожек у черновика ему не видно, а дела — его. Поставщик написал про
     вывоз, сообщить ему дату или отправить акт, «Ждём акт». Окно машины и её страница — одним куском. --}}
@props(['offer'])
@php
    $trip = auth()->user()?->canEditDeals() ? $offer->pickup() : null;
    $due = $trip ? \App\Logistics\PickupLetters::due($offer) : null;
@endphp
@if ($trip)
    <x-logistics.supplier-wrote :t="$trip" :action="'/offers/'.$offer->number.'/pickup-letter-done'" alone/>
    @if ($due)<x-route.pickup-letter :offer="$offer" :due="$due"/>@endif
    <x-logistics.waits-act :offer="$offer"/>
@endif
