{{-- «Вывоз» / «Назначить вывоз» дорожки машины (`x-logistics.lane`) — своим куском: приходит фоном (29.12.2026, `DeferredSheets`). --}}
@props(['offer', 'id'])
@php $t = $offer->pickup(); @endphp
<x-ui.sheet :id="$id" :title="$t->channel ? 'Вывоз' : 'Назначить вывоз'" tall>
    <x-logistics.assign-form :transport="$t" :offer="$offer" :action="'/offers/'.$offer->number.'/pickup'" :prefix="$id" context/>
</x-ui.sheet>
