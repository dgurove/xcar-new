{{-- Коды машины чипами под названием — одни в окне машины CRM, на странице предложения, в окнах парковки и логистики
     (11.11.2026: было три разметки, в окне предложения убыток без логотипа вендора): № предложения (у черновика его нет —
     он ещё не выставлен), убыток или ДЛ с логотипом вендора (номера нет — логотип с именем), VIN — копируются нажатием.
     no-ref — без убытка. `pill` — в шапке страницы машины (CRM и парковка, ряд `.car-head`, 20.12.2026, владелец: «в CRM одни стили,
     в park другие… к единым дверям»): коды капсулами ростом с метки, логотип вендора 18; в окнах и строках — мелкими тегами.
     `vin` и `number` = false — не показывать. Госномер — не здесь, а сразу за названием (`x-ui.plate copy`, вариант D3). Что не так (`x-park.alerts`) — слотом. --}}
@props(['offer' => null, 'vendorId' => null, 'ref' => null, 'vin' => null, 'number' => null, 'lease' => false, 'noRef' => false, 'pill' => false])
@php
    $vendorId ??= $offer?->vendor_id;
    $ref ??= $offer?->claim_ref;
    $vin ??= $offer?->vin;
    $number ??= $offer && \App\Offers\OfferNumber::isPublic($offer) ? (string) $offer->number : null;
    $lease = $lease || (bool) $offer?->leaseRef();
    $chip = $pill ? 'pill pill-plain nums' : 'tag nums';
@endphp
@if ($number)<span class="{{ $chip }} gap-1">№<x-ui.copy-code :value="$number" done="Номер в буфере"/></span>@endif
@if ($noRef)
@elseif ($ref)<x-vendor.ref :vendor-id="$vendorId" :ref="$ref" :prefix="$lease ? 'ДЛ' : null" copy :class="$pill ? $chip.' !items-center gap-1.5 [&_.vendor-logo]:size-[18px]' : $chip"/>
@elseif ($vendorId && ($vendor = \App\Vendors\Vendor::badges()->get($vendorId)))<x-vendor.name :vendor="$vendor" :class="$pill ? 'pill pill-plain' : 'tag'"/>@endif
@if ($vin)<x-ui.vin-code :vin="$vin" :class="$pill ? 'pill pill-plain nums' : 'tag'"/>@endif
{{ $slot }}
