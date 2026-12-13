{{-- Окно строки «Избранного» для ушедшего в архив менеджера (`Offer::isArchivedFor`, 06.12.2026, владелец: машина ещё
     `Offer::ARCHIVE_DAYS` дней висит в избранном, чтобы написать «верните в продажу»). Как архивная страница (`site/offers/archived`):
     «в архиве» у названия, фото, цена как была на витрине, город, характеристики, описание; действие одно — «Написать» (чат по ТС
     с площадкой). Ни срока приёма, ни подтверждения, ни меток; закладка в полосе — только снять (`FavoriteController::toggle`). --}}
@php $price = \App\Offers\PriceView::for($offer, auth()->user()); @endphp
<x-ui.detail>
    <x-ui.row-card href="/offers/{{ $offer->number }}" :title="$offer->titleWithYear()" :photos="$offer->visiblePhotos()" :offer="$offer" :facts="array_slice($offer->facts(), 1)" :action="false">
        <x-slot:badge><span class="title-state text-ink-muted">в архиве</span></x-slot:badge>
        <x-slot:line>
            @if ($offer->saleCity())<x-ui.place>{{ $offer->saleCity()->title() }}</x-ui.place>@endif
        </x-slot:line>
        <x-slot:tools>
            @if ($offer->isFavoriteOf(auth()->user()))<x-offer.favorite :offer="$offer" variant="bar"/>@endif
        </x-slot:tools>
        <x-slot:aside>
            @if ($price->shown())<span class="nums block whitespace-nowrap text-lg">@if ($price->withFrom())<span class="text-ink-muted">{{ $price::money($price->from) }}&nbsp;→</span> @endif<span class="font-semibold">{{ $price::money($price->to) }}&nbsp;₽</span>@if ($price->vat) <span class="text-xs font-normal text-ink-muted">с НДС</span>@endif</span>@endif
        </x-slot:aside>
        <x-slot:actions>
            @if ($canChat)<a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" class="btn btn-s btn-accent relative flex-1 whitespace-nowrap sm:flex-none">Написать@if ($chat?->unread_for_user)<span class="badge nums ml-1">{{ $chat->unread_for_user }}</span>@endif</a>@endif
        </x-slot:actions>
        @if ($offer->publicDescription())<p class="mt-3 whitespace-pre-line text-sm text-ink-muted">{{ $offer->publicDescription() }}</p>@endif
    </x-ui.row-card>
</x-ui.detail>
