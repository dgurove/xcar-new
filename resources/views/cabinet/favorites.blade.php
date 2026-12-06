@php $view = \App\Support\ListView::pick(request(), $offers->total()); @endphp
<x-ui.cabinet title="Избранное" :detail="$detail">
    @if ($offers->isEmpty())
        <x-ui.empty href="/offers" link="В предложения">Пока пусто</x-ui.empty>
    @else
        <x-ui.toolbar :sort="$sort" name="favorites"><x-slot:extra><x-ui.view-switch :current="$view"/></x-slot:extra></x-ui.toolbar>
        @if (\App\Support\ListView::isTable($view))
        @php $columns = \App\Http\Site\CatalogController::table(auth()->user()?->bidsOnSite() ?? false, $sort, mine: auth()->user()?->bidsOnSite() ?? false); @endphp
        <x-ui.table id="favorites" :view="$view" :table="$columns" :portion="$offers">
            <x-slot:head><x-table.head :table="$columns" :sort="$sort"/></x-slot:head>
            @foreach ($offers as $offer)<x-offer.site-table-row :offer="$offer" :table="$columns"/>@endforeach
        </x-ui.table>
        @else
        <div class="{{ \App\Support\ListView::containerClass($view) }}" data-controller="ticker">
            {{-- Ушедшее из продажи (`in_archive`, `ListsController::favorites`) — плиткой архива: без срока, «Написать». --}}
            @foreach ($offers as $offer)
                @if ($offer->in_archive)<x-offer.archive-card :offer="$offer" :view="$view" favorite/>@else<x-offer.card :offer="$offer"/>@endif
            @endforeach
        </div>
        @endif
        <x-ui.pager :of="$offers" :sizes="\App\Support\ListView::perSizes($view)"/>
    @endif
</x-ui.cabinet>
