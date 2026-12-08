{{-- Подтверждения предложения — одно на редактор и карточка строки. Ждущие — по сумме вниз, при равной сумме выше тот,
     кто подтвердил раньше (01.11.2026, начальник: «кто первый подтвердил, тот и победил»); «Лучшей» нет, когда подтвердил —
     справа в строке суммы (владелец: так и порядок виден). Со сделкой — принятое сверху со ссылкой в сделку («Перейти к сделке»: «Открыть сделку» читали как
     действие, которое ещё не сделано, 18.10.2026), ниже «Резерв N»: остальные ждущие не отклоняются,
     выбранный передумал — «Отдать» другому. Отклонённые и отозванные — свёрнуто. Внизу — «+ Подтверждение» (админ или модератор
     вносит за менеджера или «Себе», `x-offer.bid-for`), у предложения в продаже и в сделке. --}}
@php
    use App\Offers\BidState;
    // Идущая сделка, а в редакторе (`inside`) — и состоявшаяся: её принятое подтверждение сверху.
    $deal = $offer->deal ?? (($inside ?? false) ? ($deal ?? null) : null);
    // Гаражные (без цены) — после ценовых.
    $active = $offer->bids->where('state', BidState::Active)
        ->sortBy([fn ($a, $b) => $a->isGarage() <=> $b->isGarage(), ['amount', 'desc'], ['created_at', 'asc'], ['id', 'asc']])->values();
    // Для гаражных — одним запросом на список: сколько машин у каждого уже в гараже.
    $garageBids = $offer->bids->filter->isGarage();
    $parked = $garageBids->isEmpty() ? collect() : \App\Garage\Car::whereIn('manager_id', $garageBids->pluck('user_id'))
        ->whereNotIn('state', [\App\Garage\CarState::Sold, \App\Garage\CarState::Settled])->selectRaw('manager_id, count(*) as n')->groupBy('manager_id')->pluck('n', 'manager_id');
    $accepted = $deal ? $offer->bids->firstWhere('id', $deal->bid_id) : null;
    // Подтверждения параллельных сделок — их блоком «Параллельно» (07.11.2026), не в «Ещё».
    $parallelBids = \App\Offers\Deal::where('offer_id', $offer->id)->parallel()->pluck('bid_id')->filter();
    // Заменённое новой ценой — не отдельное подтверждение: смена цены видна в «Истории».
    $rest = $offer->bids->reject(fn ($b) => in_array($b->state, [BidState::Active, BidState::Replaced], true) || $b->is($accepted) || $parallelBids->contains($b->id))->sortByDesc('created_at')->values();
    // Чат с менеджером у каждой строки (19.11.2026) — чаты машины одним запросом.
    $chats = \App\Chats\Chat::byManager($offer);
    $showAccepted = $accepted && ! ($compact ?? false);
    // «+ За менеджера» в шапке карточки (`addHead`, `x-offer.bid-for head`) — тогда здесь его нет.
    $add = ! ($addHead ?? false) && auth()->user()?->canEditDeals() && in_array($offer->state, [\App\Offers\OfferState::Open, \App\Offers\OfferState::Sold], true);
    // Подпись группы ждущих: при сделке — «Резерв N»; «+ За менеджера» справа в ней, без подписи — внизу справа.
    $capActive = $showAccepted || $offer->deal || $parallelBids->isNotEmpty();
@endphp
{{-- Группы строк через линию (.list), а не плашка на каждое подтверждение. --}}
<div class="flex flex-col gap-2">
    {{-- Окно машины (`compact`, 12.11.2026): принятое не повторяется — его цена справа в шапке, менеджер в сведениях. --}}
    @if ($showAccepted)
        <div>
            <div class="list-cap !px-1">Принято</div>
            <div class="list"><x-offer.bid :bid="$accepted" :offer="$offer" :parked="$parked" :chats="$chats" :deal-url="($inside ?? false) ? null : $offer->crmPath()" :deal="$offer->deal?->bid_id === $accepted->id ? $offer->deal : null"/></div>
        </div>
    @endif
    @if ($parallelBids->isNotEmpty() && auth()->user()?->canManageCrm())
        @include('admin.offers.parallels', ['offer' => $offer, 'main' => $offer->deal, 'chats' => $chats])
    @endif
    @if ($active->isNotEmpty() || ($add && $capActive))
        <div>
            @if ($capActive)
                <div class="list-cap !items-center !px-1 justify-between">@if ($active->isNotEmpty())<span>Резерв <span class="nums">{{ $active->count() }}</span></span>@endif @if ($add)<x-offer.bid-for :offer="$offer" cap class="ml-auto"/>@endif</div>
            @endif
            @if ($active->isNotEmpty())
                <div class="list">
                    @foreach ($active as $bid)
                        <x-offer.bid :bid="$bid" :offer="$offer" :parked="$parked" :chats="$chats"/>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
    @if ($rest->isNotEmpty())
        <details class="mt-1">
            <summary class="letter-link cursor-pointer">Ещё {{ $rest->count() }}</summary>
            <div class="list mt-2">@foreach ($rest as $bid)<x-offer.bid :bid="$bid" :offer="$offer" :parked="$parked" :chats="$chats"/>@endforeach</div>
        </details>
    @endif
    {{-- Та же машина в закупке (29.10.2026, владелец: «не видно в подтверждениях, сколько за неё предлагали в закупке»):
         последняя цена каждого менеджера и наша — группой после подтверждений продажи. --}}
    @if (auth()->user()?->canManageCrm() && $offer->purchaseCar?->hasPrices())
        <div @class(['px-1 text-sm text-ink-dim', 'mt-2' => $offer->bids->isNotEmpty()])>В закупке № {{ $offer->purchaseCar->purchase->number }}</div>
        @include('admin.offers.purchase-prices', ['car' => $offer->purchaseCar])
    @endif
    @if ($add && ! $capActive)
        <div class="list-cap !px-1 justify-end"><x-offer.bid-for :offer="$offer" cap/></div>
    @endif
</div>
