{{-- Строка таблицы предложений на сайте (менеджер, покупатель, избранное). Ячейка в два этажа: название с
     «рекомендуем», под ним номер, приём (срок с иконкой секундомера, 07.10.2026: «осталось» и голое «12 д 5 ч» владельцу не нравились)
     и город; от 640 номер, приём и город встают
     столбцами. Справа цена так, как видит человек, или «Узнать», под ней заявленная, на телефоне без «сколько прошло» (07.10.2026, владелец: «зачем писать 2 дн»), на ПК — столбцом. Нажатие — карточка.
     Столбцы — `CatalogController::table` (шапка и заголовки пачек — по нему же).
     Ушедшее из продажи в «Избранном» (`in_archive`, 06.12.2026) — архивной строкой, как плитка `x-offer.archive-card`: ни срока,
     ни точек, ни своей цены, «в архиве» на месте срока, цена как была; нажатие — архивное окно с «Написать». --}}
@props(['offer', 'table', 'context' => null, 'estimate' => null, 'only' => false])
@php
    $user = auth()->user();
    $n = $offer->number;
    $archived = (bool) ($offer->in_archive ?? false);
    $gallery = ! $archived && $offer->isGallery();
    $price = \App\Offers\PriceView::for($offer, $user);
    $bids = $user?->bidsOnSite() ?? false;
    $left = $gallery || $archived || !$bids ? null : $offer->secondsLeft();
    // У того, кому машина «только вам», — срок эксклюзива вместо общего срока приёма (19.12.2026, `Offer::onlyYouUntil`).
    $onlyUntil = $only && ! $archived ? $offer->onlyYouUntil($user) : null;
    // Новое и горящее — точкой перед названием, как непрочитанное (владелец 10.10.2026); горящее важнее.
    // Отдано на оценку (11.10.2026): ход менеджера — оранжевой точкой; у черновика номер временный, его не пишем.
    // Открыто только ему (пачка «Открыты только Вам», 11.10.2026) — красной точкой, важнее нового и горящего.
    // Срочное (12.10.2026) — огненной точкой, важнее всего, кроме оценки.
    // Уценка (28.12.2026, `Offers\Markdown`) — жёлтой, после горящего; словом «Уценка» рядом — всегда.
    $markdown = ! $archived && \App\Offers\Markdown::shown($offer, $user);
    $tone = match (true) {
        $archived => null,
        $estimate !== null => $estimate->isGiven() ? null : 'hot',
        $offer->isUrgent() => 'urgent',
        $only => 'only',
        $gallery => null,
        $bids && $offer->isEndingSoon() => 'hot',
        $markdown => 'markdown',
        $offer->isFresh() => 'fresh',
        default => null,
    };
    $myBid = $bids && !$gallery && !$archived && $offer->relationLoaded('bids') ? $offer->bids->firstWhere('user_id', $user->id) : null;
    // Галерея: «Проявить интерес» прямо в строке (владелец 11.10.2026: в строчном виде кнопки не хватало), как у плитки.
    $myInterest = $gallery && $user ? ($offer->relationLoaded('interests') ? $offer->interests->firstWhere('user_id', $user->id) : $offer->interests()->where('user_id', $user->id)->first()) : null;
    $href = $context?->offerUrl($offer) ?? '/offers/'.$n;
    // Сколько прошло — с тех пор, как открылось этому человеку (волна, показ), как и точка «новое».
    $since = $offer->openedAt() ?? $offer->created_at;
    $city = $offer->saleCity()?->title();
    // Телефон (15.11.2026, владелец: «не резать, если справа есть место»): обычная цена — концами строк названия и номера, без
    // столбца; оценка и галерея (кнопки) — столбцом, как было.
    $plainEnd = $table->has('price') && ! $estimate && ! $gallery;
@endphp
{{-- У архивной якоря живых обновлений нет, как у плитки архива: события продажи сняли бы строку. --}}
<tr data-detail-key="{{ $n }}" data-search-row id="offer-{{ $n }}" @unless ($archived) data-offer-number="{{ $n }}" @endunless @if ($user) data-viewed-key="{{ $n }}" @endif @if ($offer->viewed) data-viewed @endif>
    @foreach ($table->columns as $key => $col)
        @switch($key)
        @case('title')
    <td class="{{ $col->classes() }}">
        <x-ui.row-link :key="$n"><span class="cell-title">@if ($tone && $tone !== 'urgent')<span class="card-tone card-tone--{{ $tone }}" aria-label="{{ $estimate ? 'Нужно оценить' : match ($tone) { 'only' => 'Только вам', 'hot' => 'Горящее', 'markdown' => 'Уценка', 'urgent' => 'Срочно', default => 'Новое' } }}"></span>@endif<span class="cell-name">{{ $offer->title() }}@if ($year = $offer->carRecord()->year)<span class="cell-year"> {{ $year }}</span>@endif</span>@if ($offer->recommended)<x-offer.recommended/>@endif{{ "" }}@if ($offer->isUrgent())<x-offer.urgent/>@endif{{ "" }}@if ($plainEnd)<span class="line-end sm:hidden">@if ($price->shown()){{ $price::money($price->to) }} <x-offer.price-vat :price="$price"/>@else<span class="text-accent-text">Узнать</span>@endif</span>@endif</span></x-ui.row-link>
        <span @class(['cell-sub', 'cell-sub--wrap' => $plainEnd])>
            @unless ($estimate)<span class="sm:hidden">№ {{ $n }}</span>@endunless
            @if ($estimate)@unless ($estimate->isGiven())<span class="cell-timer sm:hidden"><x-ui.icon name="deadline" class="size-[1.2em]"/><x-offer.estimate-left :estimate="$estimate" word=""/></span>@endunless
            @elseif ($gallery)<x-offer.gallery-left :offer="$offer" word="" class="sm:hidden"/>
            @elseif ($onlyUntil)<x-offer.only-left :until="$onlyUntil" word="только вам" plain class="cell-timer sm:hidden"/>
            @elseif ($left !== null && $left > 0)<span class="cell-timer sm:hidden {{ $offer->isEndingSoon() ? 'text-urgent' : 'text-ink-muted' }}"><x-ui.icon name="deadline" class="size-[1.2em]"/><span class="nums" data-controller="timer" data-timer-until-value="{{ $offer->closesAt()->toIso8601String() }}" data-timer-done-value="приём закрыт" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($offer->closesAt(), '') }}</span></span>
            @elseif ($archived)<span class="sm:hidden">в архиве</span>
            @elseif ($bids && !$offer->openFor($user))<span class="sm:hidden">приём закрыт</span>@endif
            @if ($plainEnd && ($price->withFrom() && $price->shown() || $myBid))<span class="line-end sm:hidden">@if ($price->shown() && $price->withFrom())<span>{{ $price::money($price->from) }}</span>@endif{{ "" }}@if ($myBid?->hasPendingCounter())<span class="text-accent-text">контр {{ $price::money($myBid->counter_amount) }}</span>@elseif ($myBid)<span>{{ $myBid->isGarage() ? 'в гараж' : 'ваша '.$price::money($myBid->amount) }}</span>@endif</span><span class="line-break sm:hidden"></span>@endif
            {{-- На телефоне — только там, где точка другого цвета (срочное, горящее): жёлтая говорит сама, а слово давало третий этаж.
                 У слова тогда своя жёлтая точка (28.12.2026, владелец: видны обе отметки). --}}
            @if ($markdown)<span @class(['whitespace-nowrap', 'max-sm:hidden' => $tone === 'markdown'])>@if ($tone !== 'markdown')<span class="card-tone card-tone--markdown"></span>@endif{{ "" }}уценка</span>@endif
            @if ($city)<x-ui.place class="sm:hidden">{{ $city }}</x-ui.place>@endif
            {{-- Открывал — «просмотрено» (`ReadOffer`); показывает `data-viewed` строки, его же ставит клик (`core/seen.js`). --}}
            @if ($user && ! $archived)<span class="row-viewed">просмотрено</span>@endif
        </span>
    </td>
        @break
        @case('number')
    <td class="{{ $col->classes() }}">{{ $estimate ? '' : $n }}</td>
        @break
        @case('deadline')
    <td class="{{ $col->classes() }}">
        @if ($estimate)@unless ($estimate->isGiven())<span class="cell-timer"><x-ui.icon name="deadline" class="size-[1.2em]"/><x-offer.estimate-left :estimate="$estimate" word=""/></span>@endunless
        @elseif ($gallery)<x-offer.gallery-left :offer="$offer"/>
        @elseif ($onlyUntil)<x-offer.only-left :until="$onlyUntil" word="только вам" plain class="cell-timer"/>
        @elseif ($left !== null && $left > 0)<span class="cell-timer {{ $offer->isEndingSoon() ? 'text-urgent' : 'text-ink-muted' }}"><x-ui.icon name="deadline" class="size-[1.2em]"/><span class="nums" data-controller="timer" data-timer-until-value="{{ $offer->closesAt()->toIso8601String() }}" data-timer-done-value="Приём закрыт" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($offer->closesAt(), '') }}</span></span>
        @elseif ($archived)<span class="text-ink-muted">В архиве</span>
        @elseif ($bids && !$offer->openFor($user))<span class="text-ink-muted">Приём закрыт</span>@endif
    </td>
        @break
        @case('city')
    <td class="{{ $col->classes() }}">@if ($city)<x-ui.place class="whitespace-nowrap text-ink-muted">{{ $city }}</x-ui.place>@endif</td>
        @break
        @case('price')
    <td class="{{ $col->classes() }}{{ $plainEnd ? ' phone-off' : '' }}">
        {{-- На оценке: «Оценить» в строке, оценил — его сумма; под ней заявленная — ориентир (закупочной на сайте нет). --}}
        {{-- Корректировка — цена XCAR числом, как цена в строке; оценка — кнопкой. Под ними заявленная. --}}
        @if ($estimate)
            {{-- Как цена соседних строк: «заявленная → …» — «Нужна оценка» или цена XCAR; оценил — его сумма. --}}
            @php $from = $estimate->showsDeclared() ? $offer->declaredPrice() : null; @endphp
            @if ($estimate->isGiven())<span>ваша {{ $price::money($estimate->amount) }}</span>
            @else
                {{-- На телефоне (30.10.2026, владелец: «полный пиздец») — одно значение справа и подпись под ним: заявленная, под
                     ней «нужна оценка»; кнопки в строке нет — нажатие открывает карточку с «Оценить». --}}
                @if ($from)<span class="text-ink-muted max-sm:block max-sm:text-ink">{{ $price::money($from) }}<span class="max-sm:hidden"> → </span></span>@endif
                @if ($estimate->isCorrection()){{ $price::money($estimate->base_price) }} <x-offer.price-vat :price="$price" slotted/>
                @else<span class="text-urgent max-sm:block max-sm:text-sm">@if ($from)<span class="sm:hidden">нужна оценка</span><span class="max-sm:hidden">Нужна оценка</span>@else{{ 'Нужна оценка' }}@endif</span>
                @endif
                @unless ($estimate->isCorrection())<span @class(['ice-zone' => \App\Offers\Debts\Freezes::here()])><a href="{{ $href }}" class="btn btn-get mt-1 max-sm:hidden">Оценить</a></span>@endunless
            @endif
        @elseif ($gallery)<a href="{{ $myInterest ? $href : $href.(str_contains($href, '?') ? '&' : '?').'interes=1' }}" class="btn btn-get {{ $myInterest ? 'btn-get-done' : ($offer->acceptsInterest() ? '' : 'btn-get-quiet') }}">{{ $user->isBuyer() ? ($myInterest ? 'Сообщим о продаже' : 'Сообщить о продаже') : ($myInterest ? 'Интерес отмечен' : 'Проявить интерес') }}</a>
        @elseif ($price->shown())@if ($price->withFrom())<span class="hidden text-ink-muted lg:inline">{{ $price::money($price->from) }} → </span>@endif{{ $price::money($price->to) }} <x-offer.price-vat :price="$price" slotted/>@elseif (!$gallery)<span class="text-accent-text">Узнать</span>@endif
        {{-- Заявленная (менеджеру — закупочная для него) под ценой, пока стрелка «от → до» не влезает. --}}
        @if (! $estimate && $price->shown() && $price->withFrom())<span class="cell-sub lg:hidden">{{ $price::money($price->from) }}</span>@endif
        {{-- Своя цена — столбцом «Ваша цена» от 640 (`mine`), на телефоне — под ценой. --}}
        @if ($myBid?->hasPendingCounter())<span @class(['cell-sub text-accent-text', 'sm:hidden' => $table->has('mine')])>контр {{ $price::money($myBid->counter_amount) }}</span>@elseif ($myBid)<span @class(['cell-sub', 'sm:hidden' => $table->has('mine')])>{{ $myBid->isGarage() ? 'в гараж' : 'ваша '.$price::money($myBid->amount) }}</span>@endif
    </td>
        @break
        @case('mine')
    <td class="{{ $col->classes() }}">@if ($myBid)<span @class(['text-accent-text' => $myBid->hasPendingCounter()])>{{ $myBid->isGarage() ? 'в гараж' : $price::money($myBid->amount) }}</span>@if ($myBid->hasPendingCounter())<span class="cell-sub text-accent-text">контр {{ $price::money($myBid->counter_amount) }}</span>@endif @endif</td>
        @break
        @case('since')
    <td class="{{ $col->classes() }}">{!! \App\Support\Ago::time($since) !!}</td>
        @break
        @endswitch
    @endforeach
</tr>
