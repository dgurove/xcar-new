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
        @case ('deal.receiver')
            <x-deal.receiver-sheet :deal="$a['deal']" :id="'receiver-crm-'.$a['deal']->id" :action="'/work/deals/'.$a['deal']->id.'/receiver'"/>
            @break
        @case ('logistics.assign')
            {{-- Вывоз за секунду могли закрыть — тогда шторки нет. --}}
            @if ($offer->pickup()?->isOpen())<x-logistics.assign-sheet :offer="$offer" :id="'pickup-'.$offer->number"/>@endif
            @break
        @case ('task.new')
            @include('tasks.new-sheet', ['id' => 'task-new-'.$offer->number, 'offer' => $offer])
            @break
        @case ('car.edit')
            {{-- Поля города, что уже стоят в форме окна у «Цен», второй раз не рисуются (`SaleCity::taken`). --}}
            @php \App\Offers\SaleCity::mark($offer, $a['form'], $a['taken'] ?? []); @endphp
            @include('admin.offers.car-sheet', ['carForm' => $a['form'], 'carRequired' => $a['required']])
            @break
    @endswitch
@endforeach
