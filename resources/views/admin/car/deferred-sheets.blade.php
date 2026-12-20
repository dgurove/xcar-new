{{-- Отложенные шторки страницы и окна машины одним ответом (`DeferredSheets`, `CarSheetsController`): каждая — тем же куском, что
     рисуется сразу, по рецепту пустой шторки. Новый кусок — ветка здесь и строка в `DeferredSheets::PARTS`. --}}
@foreach ($items as [$id, $part, $a])
    @switch ($part)
        @case ('deal.buyer-data')
            <x-deal.buyer-data-sheet :deal="$a['deal']" :key="(string) ($a['key'] ?? '')" :ready="(bool) ($a['ready'] ?? false)" :for="(string) ($a['for'] ?? 'договора')" :change="(bool) ($a['change'] ?? false)" :lead="(bool) ($a['lead'] ?? false)"/>
            @break
        @case ('offer.bid-for')
            <x-offer.bid-for :offer="$offer"/>
            @break
        @case ('car.edit')
            @include('admin.offers.car-sheet', ['carForm' => $a['form'], 'carRequired' => $a['required']])
            @break
    @endswitch
@endforeach
