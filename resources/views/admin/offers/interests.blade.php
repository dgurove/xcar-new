{{-- Интерес в дорожке редактора: карточкой «Интерес N» с группой строк `x-offer.interests`. У черновика в галерее — карточка
     «Галерея»: сначала до какого времени он там, потом интерес (13.10.2026). --}}
@php $gallery = $offer->isGallery(); $n = $offer->interests->count(); @endphp
<x-ui.card :title="$gallery ? 'Галерея' : 'Интерес'.($n ? ' '.$n : '')">
    @if ($gallery)
        {{-- Срок — карандашом справа (05.12.2026, владелец): шторка «Срок в галерее», `ShowInGallery::extend`. --}}
        <div class="mb-3 flex items-center gap-2" @if (auth()->user()?->canManageCrm()) data-controller="sheet" @endif>
            <div class="detail-line min-w-0 flex-1"><span>до {{ \App\Support\Ago::html($offer->gallery_until, true, words: false) }}</span><x-offer.gallery-left :offer="$offer"/></div>
            @if (auth()->user()?->canManageCrm())
                <button type="button" class="btn btn-quiet btn-round size-9 shrink-0" data-action="sheet#open" aria-label="Изменить срок"><x-ui.icon name="edit" class="size-4"/></button>
                <x-ui.sheet :id="'gallery-until-'.$offer->number" title="Срок в галерее">
                    <form method="post" action="/offers/{{ $offer->number }}/gallery-until" class="flex flex-col gap-4">
                        @csrf<input type="hidden" name="_sheet" value="gallery-until-{{ $offer->number }}">
                        <div class="fields"><x-ui.field name="until" :id="'gallery-until-field-'.$offer->number" label="До" type="datetime-local" :value="old('until', $offer->gallery_until->format('Y-m-d\TH:i'))" :min="now()->format('Y-m-d\TH:i')" required/></div>
                        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            @endif
        </div>
    @endif
    <x-offer.interests :offer="$offer"/>
</x-ui.card>
