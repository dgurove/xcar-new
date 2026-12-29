{{-- Карточка оффера — одна разметка на строку и плитку, раскладку задаёт контейнер .cards
     (сетка областей: media, body, extra, star, aside, place, action). Закладка, цена и город —
     прямые дети карточки: закладка в правом верхнем углу, под ней цена, внизу кнопка, город
     слева вровень с кнопкой. Якорь живых обновлений: id и data-offer-number. Витрина; в CRM — x-offer.crm-card. --}}
@props(['offer', 'context' => null, 'estimate' => null, 'only' => false, 'cover' => false])
@php
    $user = auth()->user();
    $n = $offer->number;
    $gallery = $offer->isGallery();
    $price = \App\Offers\PriceView::for($offer, $user);
    $prices = $price->visible;
    $href = $context?->offerUrl($offer) ?? "/offers/{$n}";
    // Главный кадр — первый видимый: у лота Мигторга их под сотню, перебираем раз. В ленте (`cover`, 21.10.2026) — только
    // обложка: остальные кадры там не листаются, а в разметке стоили 5 картинок, точки и стрелки на плитку.
    $photos = $offer->visiblePhotos()->take($cover ? 1 : 6)->values();
    $canBid = ($user?->bidsOnSite() ?? false) && ($offer->bidsOpen() || $offer->canBidInDeal($user));
    // Интерес уже отмечен? У покупателя, а в галерее у всех (08.10.2026). Каталог грузит его одним запросом, иначе — точечно.
    $myInterest = $user && ($user->isBuyer() || $gallery) ? ($offer->relationLoaded('interests') ? $offer->interests->firstWhere('user_id', $user->id) : $offer->interests()->where('user_id', $user->id)->first()) : null;
    $seen = $user?->isManager() && !$gallery ? \App\Offers\Showing::remembered($offer->id) : null;
    // «Открыть покупателям» — значком рядом с «Подтвердить», число видящих — бейджем на нём (чипа «видят N» тогда нет); только
    // когда есть покупатели в «Выбранных» (12.10.2026), иначе все и так видят всё — чип «видят N».
    $canShow = $user?->isManager() && $offer->state === \App\Offers\OfferState::Open && \App\Offers\Showing::pickable($user);
    // Первые две карточки страницы — кадр с высоким приоритетом (счётчик на запросе).
    $nth = request()->attributes->get('card.nth', 0);
    request()->attributes->set('card.nth', $nth + 1);
    $eager = $nth < 2;
    $bidder = $user?->bidsOnSite() ?? false;
    // Горящее важнее нового: полоса у плитки под кадром, точка у строки (владелец 10.10.2026). Горящее — тем, кто видит срок.
    // Отдано на оценку (11.10.2026): ход менеджера — оранжевой полосой, как горящее; оценил — без полосы, ждём админа.
    // Открыто только ему («Открыты только Вам», 11.10.2026) — красной полосой, важнее нового и горящего.
    // Срочное (12.10.2026) — огненной полосой, важнее всего, кроме оценки.
    // Уценка (28.12.2026, `Offers\Markdown`) — жёлтой, после горящего; словом «Уценка» рядом — всегда.
    $markdown = \App\Offers\Markdown::shown($offer, $user);
    $tone = match (true) {
        $estimate !== null => $estimate->isGiven() ? null : 'hot',
        $offer->isUrgent() => 'urgent',
        $only => 'only',
        $gallery => null,
        $bidder && $offer->isEndingSoon() => 'hot',
        $markdown => 'markdown',
        $offer->isFresh() => 'fresh',
        default => null,
    };
    // Своё действующее подтверждение — «Ваша цена» вместо «Подтвердить». Каталог догружает его одним запросом.
    $myBid = $bidder && !$gallery ? ($offer->relationLoaded('bids') ? $offer->bids->firstWhere('user_id', $user->id)
        : $offer->bids()->ofManagers()->where('user_id', $user->id)->whereIn('state', [\App\Offers\BidState::Active, \App\Offers\BidState::Accepted])->first()) : null;
@endphp
<article id="offer-{{ $n }}" data-offer-number="{{ $n }}" @if ($user) data-viewed-key="{{ $n }}" @endif @if ($offer->viewed) data-viewed @endif {{ $attributes->merge(['class' => 'card group'.($tone ? ' card--'.$tone : '')]) }}>
    <x-ui.card-media :photos="$photos" :href="$href" :cat="$offer->category()->icon()" :eager="$eager" :sizes="$cover ? \App\Support\ListView::sizes(\App\Support\ListView::SHELF) : null"/>
    @if ($user && ! $estimate)<x-offer.favorite :offer="$offer"/>@endif
    @if (!$gallery && ! $estimate && $canShow)
        {{-- Кружок режима выбора: в разметке всегда, виден только когда лента в режиме (selection). --}}
        <label class="card-check"><input type="checkbox" value="{{ $offer->id }}" aria-label="Выбрать"><span><x-ui.icon name="selected" class="size-4"/></span></label>
    @endif

    <div class="card-body">
        <div class="card-title">
            <a href="{{ $href }}" class="card-name block min-w-0 flex-1 leading-snug hover:text-accent-text"><span>@if ($tone && $tone !== 'urgent')<span class="card-tone card-tone--{{ $tone }}" aria-label="{{ $estimate ? 'Нужно оценить' : match ($tone) { 'only' => 'Только вам', 'hot' => 'Горящее', 'markdown' => 'Уценка', 'urgent' => 'Срочно', default => 'Новое' } }}"></span>@endif{{ $offer->titleWithYear() }}@if ($offer->recommended)<x-offer.recommended/>@endif{{ "" }}@if ($offer->isUrgent())<x-offer.urgent/>@endif</span></a>
        </div>
        @if ($estimate)
            {{-- Срок оценки на месте срока приёма; отклонили — словом впереди, срок прежний. --}}
            @unless ($estimate->isGiven())<span class="card-when flex-wrap gap-x-1.5">@if ($estimate->rejected_at)<span class="whitespace-nowrap text-urgent">отклонили,</span>@endif<span class="inline-flex items-center gap-1 whitespace-nowrap"><x-ui.icon name="deadline" class="size-[1.2em] {{ $estimate->isOverdue() ? 'text-danger' : 'text-ink-muted' }}"/><x-offer.estimate-left :estimate="$estimate"/></span></span>@endunless
        @else
        {{-- У того, кому машина «только вам», — срок эксклюзива, а не общий срок приёма (19.12.2026). --}}
        @if ($only && ($onlyUntil = $offer->onlyYouUntil(auth()->user())))<x-offer.only-left :until="$onlyUntil"/>
        @else<x-offer.when :offer="$offer"/>
        @endif
        @endif
        {{-- «Просмотрено» — в левом верхнем углу кадра (13.10.2026, менеджеры; `ReadOffer`): в разметке всегда,
             показывает `data-viewed` карточки — его ставит и клик (`core/seen.js`), чтобы «Назад» к снимку списка уже знал. Где стоит ТС
             («На нашей парковке», «У владельца») на витрине не пишем (23.11.2026, владелец: «нельзя такое говорить»). --}}
        @if ($user)
            <div class="card-marks"><span class="mark mark-glass mark-viewed">Просмотрено</span></div>
        @endif
    </div>

    <div class="card-extra">
        {{-- КПП и привод — внутри, на странице и в окне (23.11.2026, владелец: «на карточке только марка, модель, год, метки и город»). --}}
        <x-offer.tags :offer="$offer" :facts="false" :extra="$seen && !$canShow ? ['видят '.$seen] : []"/>
    </div>
    <span class="card-aside">
        @if ($estimate)
            {{-- Как цена обычной плитки — «заявленная → продажи» (владелец 11.10.2026): у оценки на месте цены «Нужна оценка»,
                 у корректировки — цена XCAR, у оценённой («Ждут решения») — его сумма, кнопка — «Изменить». Заявленную скрыли при просьбе — без неё и без стрелки. Закупочной на сайте нет. --}}
            @php $from = $estimate->showsDeclared() ? $offer->declaredPrice() : null; @endphp
            <span class="card-price nums" data-controller="fit">
                @if ($from)<span class="card-price-from">{{ $price::money($from) }}&nbsp;→</span>@endif
                @if ($estimate->isGiven())<span class="card-price-now">{{ $price::money($estimate->amount) }}&nbsp;₽</span>
                @elseif ($estimate->isCorrection())<span class="card-price-now">{{ $price::money($estimate->base_price) }}&nbsp;₽</span> <x-offer.price-vat :price="$price"/>
                @else<span class="card-price-now font-normal text-urgent">Нужна оценка</span>@endif
            </span>
        @elseif ($prices)
            @if ($price->shown())<span class="card-price nums" data-controller="fit">@if ($price->withFrom())<span class="card-price-from">{{ $price::money($price->from) }}&nbsp;→</span> @endif<span class="card-price-now">{{ $price::money($price->to) }}&nbsp;₽</span> <x-offer.price-vat :price="$price"/></span>@endif
            @if ($price->declared)<span class="nums text-xs text-ink-muted">заявленная {{ $price::money($price->declared) }}</span>@endif
        @elseif ($gallery)
            {{-- В «Галерее» срок понятен и так; в «Избранном» и поиске рядом сроки приёма — говорим, чего осталось. --}}
            <x-offer.gallery-left :offer="$offer" class="text-sm" :word="request()->is('gallery') ? 'осталось' : 'в галерее ещё'"/>
        @else
            <span class="text-sm text-accent-text">Узнать цену</span>
        @endif
    </span>
    <div class="card-place">@if ($offer->saleCity())<x-ui.place class="truncate text-sm text-ink-muted">{{ $offer->saleCity()->title() }}</x-ui.place>@endif</div>

    {{-- Аккаунт заморожен (01.12.2026, `Freezes`): кнопки «Предложений» подо льдом, нажатие — окно; в галерее — как были. --}}
    <div @class(['card-action', 'ice-zone' => ! $gallery && \App\Offers\Debts\Freezes::here()])>
        {{-- Глагол — лаймовой капсулой .btn-get, переход («Открыть») и сделанное — тихой; чат и показ — значками. --}}
        @if ($estimate)
            <a href="{{ $href }}" class="btn btn-get nums {{ $estimate->isGiven() ? 'btn-get-quiet' : '' }}">{{ $estimate->isGiven() ? 'Изменить' : ($estimate->isCorrection() ? 'Проверить цену' : 'Оценить') }}</a>
        @elseif ($user?->isBuyer())
            {{-- Кнопка ведёт на страницу и сразу открывает форму интереса (?interes=1). --}}
            <a href="{{ $myInterest ? $href : $href.(str_contains($href, '?') ? '&' : '?').'interes=1' }}" class="btn btn-get {{ $myInterest ? 'btn-get-done' : '' }}">{{ $gallery ? ($myInterest ? 'Сообщим о продаже' : 'Сообщить о продаже') : ($myInterest ? 'Интерес отмечен' : 'Проявить интерес') }}</a>
        @elseif ($gallery || !$prices)
            <a href="{{ $href }}" class="btn btn-get {{ $myInterest ? 'btn-get-done' : ($offer->acceptsInterest() ? '' : 'btn-get-quiet') }}">{{ $gallery ? ($myInterest ? 'Интерес отмечен' : 'Проявить интерес') : 'Узнать цену' }}</a>
        @elseif ($myBid)
            {{-- Контрпредложение ждёт ответа (26.10.2026) — лаймовой кнопкой с ценой админа: ответ на странице. --}}
            @if ($myBid->hasPendingCounter())
                <a href="{{ $href }}" class="btn btn-get nums">Контрпредложение {{ \App\Support\Money::nums($myBid->counter_amount) }}</a>
            @else
                <a href="{{ $href }}" class="btn btn-get btn-get-quiet nums">{{ $myBid->isGarage() ? 'В гараж' : 'Ваша цена '.\App\Support\Money::nums($myBid->amount) }}</a>
            @endif
        @elseif ($canBid)
            {{-- Горящее без единого подтверждения (22.10.2026, владелец): рыжая «Сгорает!» вместо «Подтвердить». --}}
            @if ($offer->burningUnbid())
                <a href="{{ $href }}" class="btn btn-get btn-get-burning">Сгорает!</a>
            @else
                <a href="{{ $href }}" class="btn btn-get">Подтвердить</a>
            @endif
        @else
            <a href="{{ $href }}" class="btn btn-get btn-get-quiet">Открыть</a>
        @endif
        @if ($canShow)
            <a href="{{ $href }}" data-show-offer="{{ $offer->id }}" class="btn btn-icon relative" aria-label="{{ $seen ? 'Открыто '.$seen.' покупателям' : 'Открыть покупателям' }}"><x-ui.icon name="people" class="size-[22px]"/>@if ($seen)<span class="badge nums">{{ $seen }}</span>@endif</a>
        @endif
        @if (!$gallery && ! $estimate && $user?->canChat() && $offer->chat_enabled)
            <a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" class="btn btn-icon" aria-label="Написать в чат"><x-ui.icon name="write" class="size-[22px]"/></a>
        @endif
    </div>
</article>
