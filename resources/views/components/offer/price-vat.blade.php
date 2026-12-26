{{-- «с НДС» / «без НДС» словом после суммы — одна дверь сайта (26.12.2026, владелец: «не как метки, а в тексте после суммы:
     „268 000 → 350 000 ₽ с НДС“»). НДС поставщика не указан — ничего (`Offer::vatWord`). Размер — от кегля суммы, `.price-vat`.
     Перед куском ставят обычный пробел: не влезло — слово целиком уходит под сумму. `slotted` — место под слово держится и
     пустым (столбец таблицы: суммы стоят ровно). --}}
@props(['price' => null, 'offer' => null, 'slotted' => false])
@php $word = $price ? $price->vat : $offer?->vatWord(); @endphp
@if ($word || $slotted)<span {{ $attributes->class(['price-vat', 'price-vat--slot' => $slotted]) }}>{{ $word }}</span>@endif
