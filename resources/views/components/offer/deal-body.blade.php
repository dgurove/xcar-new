{{-- Начинка блока цены: цена, срок приёма, предложение цены или интерес, чат. --}}
@props(['offer', 'myBid' => null, 'myInterest' => null, 'chat' => null, 'canChat' => false, 'inSheet' => false])
@php
    $user = auth()->user();
    $gallery = $offer->isGallery();
    $price = \App\Offers\PriceView::for($offer, $user);
    $prices = $price->visible;
    // Срок приёма — тем, кто подтверждает; покупателю таймер ни о чём.
    $left = $gallery || !($user?->bidsOnSite() ?? false) ? null : $offer->secondsLeft();
    $canBid = ($user?->bidsOnSite() ?? false) && ($offer->bidsOpen() || $offer->canBidInDeal($user));
    $wantsInterest = $user?->canInterestIn($offer) ?? false;
    $manager = $user?->isBuyer() ? $user->manager : null;
    // Черновик, отданный этому менеджеру на оценку (11.10.2026): вместо цены и подтверждения — оценка.
    $estimate = $offer->state === \App\Offers\OfferState::Draft && $user?->isManager() ? \App\Offers\Estimate::openFor($offer, $user) : null;
@endphp
@php
    // Крестик листа — в строке цены (26.10.2026, владелец: «странно, что крестику уделена отдельная строка»); своей строкой —
    // только у оценки (там заголовок) и без цены.
    // Шторка подтверждения на телефоне — заголовком «Подтвердить предложение» без второй строки (19.12.2026, владелец выбрал «Б»
    // по макету `notes/mockups/bid-sheet-2026-12-19.html`: «заголовок без названия машины — оно и так известно»).
    $bidTitle = $inSheet && ! $estimate && $canBid && $prices ? ($myBid ? 'Изменить предложение' : 'Подтвердить предложение') : null;
    $closeInPrice = $inSheet && ! $estimate && ! $bidTitle && $price->shown();
@endphp
@if ($bidTitle)
    <div class="sheet-bar mb-4 flex items-center justify-between gap-3 lg:hidden"><h2 class="sheet-h">{{ $bidTitle }}</h2><button type="button" class="sheet-close" data-action="sheet#close" aria-label="Закрыть"><x-ui.icon name="close" class="size-[18px]"/></button></div>
@elseif ($inSheet && ! $closeInPrice)
    <div class="mb-2 flex items-center justify-end lg:hidden">@if ($estimate)<h2 class="mr-auto truncate text-lg" data-estimate-title>{{ $estimate->isCorrection() ? 'Проверить цену' : 'Оценить цену продажи' }}</h2>@endif<button type="button" class="sheet-close" data-action="sheet#close" aria-label="Закрыть"><x-ui.icon name="close" class="size-[18px]"/></button></div>
@endif

{{-- Аккаунт заморожен (01.12.2026, `Freezes`, вариант 4 макетов): цена видна, оценка, подтверждение и чат подо льдом, под ними
     строка «Аккаунт заморожен» — нажатие открывает окно. Галерея — как была. --}}
@php $ice = ! $gallery && \App\Offers\Debts\Freezes::here(); @endphp
@if ($ice)<div class="ice-zone">@endif
@if ($estimate)
    <x-offer.estimate-form :offer="$offer" :estimate="$estimate"/>
@else
@if ($price->shown())
    <x-offer.price-head :price="$price">
        @if ($closeInPrice)
            <x-slot:aside><button type="button" class="sheet-close -mr-2 -mt-1 lg:hidden" data-action="sheet#close" aria-label="Закрыть"><x-ui.icon name="close" class="size-[18px]"/></button></x-slot:aside>
        @endif
    </x-offer.price-head>
@elseif ($gallery)
    {{-- Покупателю — прямо про цену (12.10.2026: в галерее спрашивали «Цена?»). --}}
    <div class="text-lg text-accent-text">{{ $user?->isBuyer() ? 'Цена при выходе в продажу' : 'Скоро в продаже' }}</div>
    <x-offer.gallery-left :offer="$offer" class="mt-1 block text-sm"/>
@endif

{{-- Сроки — сноской над кнопкой (19.12.2026, владелец выбрал из макетов `bid-deadline-2026-12-19.html`: строки со значком —
     «не по гайдлайнам»; срок нужен в тот момент, когда жмут «Подтвердить»). «Только вам» первой строкой (Роман по Hongyan 908:
     видел только «Приём закрывается через 9 д» и думал, что у него 10 дней; `Offer::onlyYouUntil`: эксклюзив идёт и он ещё не
     подтвердил). Конец «только вам» приём не закрывает (`data-timer-soft`) — страница перечитывается. --}}
@php
    $open = $left !== null && $left > 0;
    $onlyUntil = $open ? $offer->onlyYouUntil($user) : null;
    $deadlines = null;
@endphp
@if ($open)
    @php
        ob_start();
    @endphp
    <p class="mt-5 text-center text-base text-ink-muted [text-wrap:balance]" data-closes-with-timer>
        @if ($onlyUntil)<span class="block">Только вам ещё <span class="nums font-semibold text-danger" data-controller="timer" data-timer-until-value="{{ $onlyUntil->toIso8601String() }}" data-timer-done-value="открыто всем" data-timer-soft data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($onlyUntil, '') }}</span>, потом увидят все</span>@endif
        <span class="block">Приём закроется через <span class="nums {{ $offer->isEndingSoon() ? 'font-semibold text-urgent' : '' }}" data-controller="timer" data-timer-until-value="{{ $offer->closesAt()->toIso8601String() }}" data-timer-done-value="закрыт" data-timer-coarse-value="true" data-timer-word-value="">{{ \App\Support\Ago::left($offer->closesAt(), '') }}</span></span>
    </p>
    @php
        $deadlines = new \Illuminate\Support\HtmlString(ob_get_clean());
    @endphp
@endif
@if ($open)
    <p class="mt-3 text-sm text-ink-muted" hidden data-shows-when-closed>Приём подтверждений закрыт</p>
@elseif (!$gallery && ($user?->bidsOnSite() ?? false) && !$canBid && $offer->state !== \App\Offers\OfferState::Draft)
    <p class="mt-3 text-sm text-ink-muted">Приём подтверждений закрыт</p>
@endif
@if ($deadlines && ! ($canBid && $prices)){{ $deadlines }}@endif
@if ($myBid && ! $canBid)<x-offer.my-bid :offer="$offer" :bid="$myBid" class="mt-3"/>@endif

@guest
    <a href="/login?intended={{ urlencode(request()->getRequestUri()) }}" class="btn btn-accent mt-6 w-full">{{ $gallery ? 'Войти' : 'Войти, чтобы узнать цену' }}</a>
@else
    @if ($canBid && $prices)
        <div data-closes-with-timer><x-offer.bid-form :offer="$offer" :my-bid="$myBid" :note="$deadlines"/></div>
    @elseif ($wantsInterest)
        @if ($myInterest)
            <p class="flash flash-accent mt-6">{{ $gallery ? ($user->isBuyer() ? 'Сообщим о выходе в продажу' : 'Интерес отправлен') : ($myInterest->state === \App\Offers\InterestState::New ? ($manager ? $manager->shortName().' свяжется с вами' : 'Менеджер свяжется с Вами') : 'С Вами связались') }}</p>
            @if ($myInterest->comment)<p class="mt-2 text-sm text-ink-muted">{{ $myInterest->comment }}</p>@endif
            <form method="post" action="/offers/{{ $offer->number }}/interest" class="mt-3" data-turbo-confirm="Снять интерес?" data-turbo-confirm-label="Снять" @unless ($gallery && ! $manager) data-turbo-confirm-text="{{ $manager?->shortName() ?? 'Менеджер' }} увидит, что интерес снят" @endunless>
                @csrf @method('delete')
                <button type="submit" class="btn btn-s btn-ghost w-full">Передумал</button>
            </form>
        @else
            <form method="post" action="/offers/{{ $offer->number }}/interest" class="mt-6 flex flex-col gap-3" @if ($user->isBuyer()) data-telegram-moment="bid" @endif>
                @csrf
                <textarea name="comment" rows="2" class="field-input !min-h-0 sm:text-sm" placeholder="{{ $user->isBuyer() ? 'Пара слов менеджеру' : 'Что важно уточнить' }}">{{ old('comment') }}</textarea>
                <button type="submit" class="btn btn-accent w-full">{{ $gallery && $user->isBuyer() ? 'Сообщить о продаже' : ($gallery || $user->isBuyer() ? 'Проявить интерес' : 'Узнать цену') }}</button>
            </form>
        @endif
        @if ($manager)
            {{-- Покупатель видит своего менеджера: строка-контакт без плашки, с телефоном — вся строка звонит. --}}
            <x-ui.person-row :user="$manager" class="mt-5"/>
        @endif
    @endif

    @if ($canChat)
        {{-- В шторке на телефоне чат — круглой кнопкой в плашке снизу, второй раз здесь не нужен; на ПК плашки нет. --}}
        <a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" class="btn btn-quiet mt-3 w-full {{ $inSheet ? 'max-lg:!hidden' : '' }}" data-controller="emit" data-action="emit#send" data-emit-event-param="chat:open" data-emit-wide-param="1024"><x-ui.icon name="write" class="size-5"/> {{ $manager ? 'Написать '.$manager->shortName() : 'Написать в чат' }}@if ($chat?->unread_for_user) <span class="badge">{{ $chat->unread_for_user }}</span>@endif</a>
    @endif
@endguest
@endif
@if ($ice)</div><x-ice.line class="mt-4"/>@endif
