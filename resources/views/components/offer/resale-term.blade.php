{{-- Срок «Вернуть в продажу» после отказа у поставщика без «не актуально» (06.12.2026, `SaleTerm`): машина на нашей стоянке — 2
     недели, иначе срок поставщика, не меньше недели. --}}
@props(['offer'])
@php $until = \App\Offers\SaleTerm::closeAt($offer, now(), max(\App\Offers\SaleTerm::REFUSAL_DAYS, (int) $offer->vendor?->sale_days)); @endphp
<p class="text-sm text-ink-muted">В продаже до {{ \App\Offers\Slots::phrase($until) }}</p>
