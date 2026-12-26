{{-- Плитка архива менеджера (`Offer::scopeArchivedFor`, 23.11.2026, начальник: «видеть, почему она туда попала, они не должны,
     просто архив»): раскладка `.card` та же, что у `x-offer.card` (кадр, название, цена, город, кнопка), но без всего, что говорит
     о судьбе ТС, — ни срока приёма, ни меток, ни избранного, ни своей цены, ни «Просмотрено»; цена — как была на витрине.
     Якоря живых обновлений (`data-offer-number`) нет: события каталога сняли бы плитку. Главное — «Написать» (чат по ТС с площадкой).
     favorite — закладка на кадре, как у `x-offer.card` («Избранное», 06.12.2026: ушедшее висит там архивным, чтобы снять со звезды). --}}
@props(['offer', 'view' => null, 'favorite' => false])
@php
    $price = \App\Offers\PriceView::for($offer, auth()->user());
    $href = "/offers/{$offer->number}";
    $photos = $offer->visiblePhotos()->take(6)->values();
@endphp
<article {{ $attributes->merge(['class' => 'card group']) }}>
    <x-ui.card-media :photos="$photos" :href="$href" :cat="$offer->category()->icon()" :sizes="\App\Support\ListView::sizes($view)"/>
    @if ($favorite)<x-offer.favorite :offer="$offer"/>@endif

    <div class="card-body">
        <div class="card-title">
            <a href="{{ $href }}" class="card-name block min-w-0 flex-1 leading-snug hover:text-accent-text"><span>{{ $offer->titleWithYear() }}</span></a>
        </div>
    </div>

    <span class="card-aside">
        @if ($price->shown())<span class="card-price nums" data-controller="fit">@if ($price->withFrom())<span class="card-price-from">{{ $price::money($price->from) }}&nbsp;→</span> @endif<span class="card-price-now">{{ $price::money($price->to) }}&nbsp;₽</span> <x-offer.price-vat :price="$price"/></span>@endif
    </span>
    <div class="card-place">@if ($offer->saleCity())<x-ui.place class="truncate text-sm text-ink-muted">{{ $offer->saleCity()->title() }}</x-ui.place>@endif</div>

    <div class="card-action">
        {{-- Чат по архивному открыт менеджеру, у которого оно в архиве (`Offer::chatOpenFor`), — нужен только сам чат у человека.
             Админу — «Открыть»: страница ТС у него обычная, писать самому себе незачем. --}}
        @if (auth()->user()?->isManager() && auth()->user()->canChat())
            <a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" class="btn btn-get">Написать</a>
        @else
            <a href="{{ $href }}" class="btn btn-get btn-get-quiet">Открыть</a>
        @endif
    </div>
</article>
