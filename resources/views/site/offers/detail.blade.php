{{-- Карточка строки таблицы предложений на сайте (фрейм detail) — решение без страницы:
     лента фото, метки, цена как видит человек, факты; действия — подтвердить ценой
     (быстрые кнопки полной цены и скидок, поле, комментарий; своя цена и «Отозвать»),
     проявить интерес / узнать цену («Передумал» после), чат и «Показать
     покупателям» — ссылками на страницу; избранное — в полосе у «Поделиться»; ниже описание. Формы отвечают в карточка
     (DetailBack), строка — свежей из row. --}}
@php
    use App\Offers\{OfferState, InterestState};
    $user = auth()->user();
    $n = $offer->number;
    $gallery = $offer->isGallery();
    $price = \App\Offers\PriceView::for($offer, $user);
    $bids = $user?->bidsOnSite() ?? false;
    $left = $gallery || !$bids ? null : $offer->secondsLeft();
    $href = $context?->offerUrl($offer) ?? "/offers/{$n}";
    $canBid = $bids && $offer->openFor($user) && $price->visible;
    $wantsInterest = $user?->canInterestIn($offer) ?? false;
    $manager = $user?->isBuyer() ? $user->manager : null;
@endphp
<x-ui.detail>
    <x-ui.row-card :href="$href" :title="$offer->titleWithYear()" :photos="$offer->visiblePhotos()" :offer="$offer" :facts="array_slice($offer->facts(), 1)" :action="false">
        {{-- Коды и метки — чипами, где и сколько осталось — фразой (`line`, как в CRM; владелец 10.10.2026: «одно к машине
             относится, другое к фактам»). --}}
        <x-slot:badge>@if (!$gallery && $offer->isFresh())<x-ui.state tone="fresh" class="title-state">новый</x-ui.state>@endif</x-slot:badge>
        <x-slot:marks>
            @if ($offer->isUrgent())<x-offer.urgent label/>@endif
            @if ($offer->recommended)<x-offer.recommended label/>@endif
            <x-ui.vin-code :vin="$offer->vinFor(auth()->user())" :copy="$offer->vinOpenTo(auth()->user())" class="tag"/>
            <x-offer.tags :offer="$offer" :facts="false" :vat="false"/>
        </x-slot:marks>
        <x-slot:line>
            @if ($offer->saleCity())<x-ui.place>{{ $offer->saleCity()->title() }}</x-ui.place>@endif
            @if ($left !== null && $left > 0)<span class="nums {{ $offer->isEndingSoon() ? 'text-urgent' : '' }}">приём <span data-controller="timer" data-timer-until-value="{{ $offer->closesAt()->toIso8601String() }}" data-timer-done-value="закрыт" data-timer-coarse-value="true">{{ \App\Support\Ago::left($offer->closesAt(), 'ещё') }}</span></span>@elseif ($bids && !$gallery && !$offer->openFor($user))<span class="text-ink-muted">приём закрыт</span>@endif
        </x-slot:line>
        {{-- Избранное — рядом с «Поделиться» в полосе окошка (21.10.2026, владелец: в окошке его не находили). --}}
        <x-slot:tools>
            @if (auth()->check() && ($offer->isGallery() || $offer->state !== \App\Offers\OfferState::Draft))<x-offer.favorite :offer="$offer" variant="bar"/>@endif
            @if ($user?->canShare())@include('admin.offers.share-button', ['class' => 'bar-btn'])@endif
        </x-slot:tools>
        <x-slot:aside>
            @if ($price->shown())
                <span class="nums block whitespace-nowrap text-lg">@if ($price->withFrom())<span class="text-ink-muted">{{ $price::money($price->from) }}&nbsp;→</span> @endif<span class="font-semibold">{{ $price::money($price->to) }}&nbsp;₽</span>@if ($price->vat) <span class="text-xs font-normal text-ink-muted">с НДС</span>@endif</span>
                @if ($price->declared)<span class="text-xs text-ink-muted nums">заявленная {{ $price::money($price->declared) }}</span>@endif
            @elseif ($gallery)
                <span class="text-sm text-accent-text">{{ $user?->isBuyer() ? 'Цена при выходе в продажу' : 'Скоро в продаже' }}</span>
                <x-offer.gallery-left :offer="$offer" class="block text-xs"/>
            @endif
        </x-slot:aside>
        <x-slot:actions>
            {{-- Аккаунт заморожен (01.12.2026, `Freezes`): действия подо льдом, ниже строка «Аккаунт заморожен»; галерея — как была. --}}
            @php $ice = ! $gallery && \App\Offers\Debts\Freezes::here(); @endphp
            @if ($ice)<div class="ice-zone flex w-full flex-wrap items-center gap-2">@endif
            @if ($canBid)
                <x-offer.bid-form :offer="$offer" :my-bid="$myBid" compact/>
            @elseif ($myBid)
                <x-offer.my-bid :offer="$offer" :bid="$myBid" class="w-full"/>
            @elseif ($wantsInterest)
                @if ($myInterest)
                    <span class="flash flash-accent w-full text-sm">{{ $gallery ? ($user->isBuyer() ? 'Сообщим о выходе в продажу' : 'Интерес отправлен') : ($myInterest->state === InterestState::New ? ($manager ? $manager->shortName().' свяжется с вами' : 'Менеджер свяжется с Вами') : 'С Вами связались') }}</span>
                    <form method="post" action="/offers/{{ $n }}/interest" class="contents" data-turbo-confirm="Снять интерес?" data-turbo-confirm-label="Снять" @unless ($gallery && ! $manager) data-turbo-confirm-text="{{ $manager?->shortName() ?? 'Менеджер' }} увидит, что интерес снят" @endunless>
                        @csrf @method('delete')
                        <button type="submit" class="pill pill-plain">Передумал</button>
                    </form>
                @else
                    <form method="post" action="/offers/{{ $n }}/interest" class="flex w-full gap-2" @if (auth()->user()?->isBuyer()) data-telegram-moment="bid" @endif>
                        @csrf
                        <input name="comment" class="field-input field-s min-w-0 flex-1 sm:text-sm" placeholder="{{ $user->isBuyer() ? 'Пара слов менеджеру' : 'Что важно уточнить' }}" value="{{ old('comment') }}">
                        <button type="submit" class="btn btn-s btn-accent shrink-0">{{ $gallery && $user->isBuyer() ? 'Сообщить о продаже' : ($gallery || $user->isBuyer() ? 'Проявить интерес' : 'Узнать цену') }}</button>
                    </form>
                @endif
            @elseif ($bids && !$gallery && !$offer->openFor($user) && $offer->state !== OfferState::Draft)
                <span class="text-sm text-ink-muted">Приём подтверждений закрыт</span>
            @endif
            @if ($canChat)<a href="{{ \App\Chats\Chat::offerPath($offer->number) }}" class="pill pill-plain"><x-ui.icon name="chat" class="size-4"/> Чат@if ($chat?->unread_for_user) <span class="badge">{{ $chat->unread_for_user }}</span>@endif</a>@endif
            @if ($user?->isManager() && $offer->state === OfferState::Open && \App\Offers\Showing::pickable($user))@php $seen = \App\Offers\Showing::countsFor($user, [$offer->id])[$offer->id] ?? 0; @endphp<a href="{{ $href }}" data-show-offer="{{ $offer->id }}" class="pill pill-plain"><x-ui.icon name="people" class="size-4"/> @if ($seen)Открыто <span class="nums">{{ $seen }}</span>@else Открыть покупателям@endif</a>@endif
            {{-- Покупателю — его менеджер с номером, одной пилюлей; нажатие — «Скопировать / Позвонить» (`tel.js`, data-tel). --}}
            @if ($ice)</div><x-ice.line class="mt-1"/>@endif
            @if ($manager?->phone)<a href="tel:+{{ $manager->phone }}" data-tel="{{ $manager->phoneFormatted() }}" class="pill pill-plain"><x-ui.avatar :user="$manager" :size="20"/> {{ $manager->shortName() }} <span class="nums">{{ $manager->phoneFormatted() }}</span></a>@endif
        </x-slot:actions>
        <x-offer.my-note :offer="$offer" bare class="mt-3"/>
        @if ($offer->publicDescription())<p class="mt-3 whitespace-pre-line text-sm text-ink-muted">{{ $offer->publicDescription() }}</p>@endif
    </x-ui.row-card>
</x-ui.detail>
