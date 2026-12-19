{{-- Форма предложения цены: кнопка полной цены и скидки (доля разницы между заявленной и продажной, `Offer::bidDiscounts`),
     которые порог не пробивают, поле с разделителями. Нижний порог не показываем — иначе все напишут ровно его; сервер
     просто не примет цену ниже. compact — в действиях карточки рядом со списком: поле с кнопкой в строку, скидки пилюлями.
     Без offer — цена машины закупки (только compact): своя дверь action и отзыв withdraw, без скидок, гаража и «за менеджера». --}}
@props(['offer' => null, 'myBid' => null, 'compact' => false, 'action' => null, 'withdraw' => null, 'note' => null])
@php
    $asking = $offer ? (int) $offer->asking_price : 0;
    $discounts = $offer ? $offer->bidDiscounts(auth()->user()) : [];
    $action ??= '/offers/'.$offer?->number.'/confirm';
    $withdraw ??= $myBid ? '/confirmations/'.$myBid->id.'/withdraw' : null;
@endphp
@php
    // Сотрудник подтверждает за менеджера (08.10.2026 админ; 08.12.2026 и модератор, и «Себе» — владелец: «как и в CRM»): та же
    // форма, в шторке в конце — за кого. «В гараж» сотруднику — всегда: «Себе» в гараж можно у любой машины, менеджеру — сервер
    // проверит галку (`PlaceBidFor`).
    $staff = $offer && auth()->user()->bidsForOthers();
    // Можно в гараж — «Подтвердить» спрашивает, куда берёт; без галки — отправляет цену, как раньше.
    $garage = $offer && ($staff || $offer->garageAllowedFor(auth()->user()));
    // Зона цены — при отправке (`bid_controller`, `Offer::bidZone`); своё ниже порога — янтарной строкой под ценой.
    $check = $offer ? '/offers/'.$offer->number.'/confirm/check' : '';
    $lowMine = $offer && $myBid && ! $myBid->isGarage() && $myBid->amount && $offer->bidZone($myBid->amount) === 'low';
    // «+ Доп. запрос…» в подтверждении (27.11.2026, Корабельников; владелец выбрал П2): та же шторка, что у «Беру в работу», галки
    // уходят с подтверждением (`bids.extra_picks`), приняли — сделка открывается с его просьбой (`WantExtra::fromBid`).
    $wantExtra = $offer && ! $staff && auth()->user()->extra_ask_button;
    $myExtra = $myBid?->extra_picks ? \App\Offers\ExtraWant::wordsOf($myBid->extra_picks, lower: true) : null;
@endphp

@if ($compact)
    @if ($offer)<x-offer.counter-card :bid="$myBid" class="w-full"/>@endif
    @php $label = $offer ? 'Цена, ₽' : 'Предложение, ₽'; @endphp
    <form method="post" action="{{ $action }}" class="flex w-full flex-col gap-2" @if ($offer) data-telegram-moment="bid" @endif data-controller="bid" data-bid-asking-value="{{ $asking }}" @if ($offer) data-bid-garage-value="{{ $garage ? 'true' : 'false' }}" data-bid-staff-value="{{ $staff ? 'true' : 'false' }}" data-bid-check-value="{{ $check }}" data-bid-warn-value="{{ \App\Offers\Warnings::BID }}" data-bid-warn-extra-value="{{ \App\Offers\Warnings::BID_EXTRA }}" data-action="submit->bid#guard change->bid#update" @else data-bid-min-value="0" @endif>
        @csrf
        @if ($offer)<input type="hidden" name="low_ok" value="{{ $errors->has('low') ? '1' : '' }}" data-bid-target="low">@endif
        <div class="flex gap-2">
            <input type="hidden" name="amount" data-bid-target="amount" value="{{ old('amount', $myBid?->amount) }}">
            <input type="text" @unless ($garage) required @endunless inputmode="decimal" autocomplete="off" enterkeyhint="go" data-check-text="Нужна цена" class="field-input field-s nums min-w-0 flex-1" placeholder="{{ $label }}" aria-label="{{ $label }}" data-bid-target="display" data-action="input->bid#input" value="{{ old('amount', $myBid?->amount ? \App\Support\Money::nums($myBid->amount) : '') }}" data-detail-focus>
            <button type="submit" class="btn btn-s btn-accent shrink-0" data-bid-target="submit">{{ $myBid ? 'Изменить' : ($offer ? 'Подтвердить' : 'Предложить') }}</button>
        </div>
        @error('amount')<p class="text-sm {{ $errors->has('low') ? 'text-urgent' : 'text-danger' }}">{{ $message }}</p>@enderror
        <p class="text-sm text-danger" data-bid-target="error" hidden></p>
        @if ($offer)
            @error('manager_id')<p class="text-sm text-danger">{{ $message }}</p>@enderror
            <div class="flex flex-wrap items-center gap-1.5">
                @if ($asking)
                    <button type="button" class="pill pill-plain nums" data-action="bid#set" data-bid-amount-param="{{ $asking }}">{{ \App\Support\Money::nums($asking) }}</button>
                    @foreach ($discounts as $percent => $price)<button type="button" class="pill pill-plain nums" data-action="bid#set" data-bid-amount-param="{{ $price }}">−{{ $percent }}%</button>@endforeach
                @endif
                <input name="comment" class="field-input field-s min-w-0 flex-1 sm:text-sm" placeholder="Комментарий" value="{{ old('comment', $myBid?->comment) }}">
            </div>
            @if ($wantExtra)<x-offer.bid-extra :offer="$offer" :my-bid="$myBid"/>@endif
            @if ($garage || $staff)<x-offer.bid-choice :offer="$offer" :garage="$garage" :staff="$staff"/>@endif
        @else
            <input name="comment" class="field-input field-s sm:text-sm" placeholder="Комментарий" value="{{ old('comment', $myBid?->comment) }}">
        @endif
    </form>
    @if ($myBid && $offer)
        <span class="text-sm text-ink-muted">@if ($myBid->isGarage())<span class="font-semibold text-ink">В гараж</span>@else Ваша цена <span class="nums font-semibold text-ink">{{ \App\Support\Money::rub($myBid->amount) }}</span>@endif, {{ mb_strtolower($myBid->state->label()) }}@if ($lowMine)<span class="block text-warn">Нужно согласование с поставщиком</span>@endif
            @if ($myExtra)<span class="block">И запросить: {{ $myExtra }}</span>@endif</span>
    @endif
    @if ($myBid)<form method="post" action="{{ $withdraw }}" class="contents">@csrf<button type="submit" class="pill pill-plain" @if ($offer) {{ \App\Offers\Warnings::html(\App\Offers\Warnings::BID_OFF, 'Да, отозвать', danger: true) }} @endif>{{ $offer ? 'Отозвать' : 'Отозвать цену' }}</button></form>@endif
@else
<x-offer.counter-card :bid="$myBid" class="mt-6"/>
<form method="post" action="{{ $action }}" class="mt-6" data-telegram-moment="bid" data-controller="bid draft" data-bid-asking-value="{{ $asking }}" data-bid-garage-value="{{ $garage ? 'true' : 'false' }}" data-bid-staff-value="{{ $staff ? 'true' : 'false' }}" data-bid-check-value="{{ $check }}" data-bid-warn-value="{{ \App\Offers\Warnings::BID }}" data-bid-warn-extra-value="{{ \App\Offers\Warnings::BID_EXTRA }}" data-action="submit->bid#guard change->bid#update">
    @csrf
    <input type="hidden" name="low_ok" value="{{ $errors->has('low') ? '1' : '' }}" data-bid-target="low">
    @if ($myBid?->isGarage())
        <p class="mb-4 text-sm text-ink-muted"><span class="font-semibold text-ink">В гараж</span>, {{ mb_strtolower($myBid->state->label()) }}@if ($myExtra)<span class="block">И запросить: {{ $myExtra }}</span>@endif</p>
    @elseif ($myBid)
        <p class="mb-4 text-sm text-ink-muted">Ваша цена <span class="nums font-semibold text-ink">{{ \App\Support\Money::rub($myBid->amount) }}</span>, {{ mb_strtolower($myBid->state->label()) }}@if ($lowMine)<span class="block text-warn">Нужно согласование с поставщиком</span>@endif
            @if ($myExtra)<span class="block">И запросить: {{ $myExtra }}</span>@endif</p>
    @endif
    {{-- Своя цена — полем сразу под ценой машины (её видно при вводе), в поле сразу продажная: другую пишут поверх; под полем
         капсулы «продажная, −2 %, −5 %» (отмечена та, чья цена в поле, `bid#update`), комментарий строкой, сроки сноской над
         кнопкой (слот `note`), на кнопке — сумма (19.12.2026, владелец по макету `notes/mockups/bid-sheet-v6-2026-12-19.html`
         и сноске `bid-deadline-2026-12-19.html`). Обводки в фокусе нет — только курсор, как в iOS. --}}
    <input type="hidden" name="amount" data-bid-target="amount" value="{{ old('amount', $myBid?->amount ?? ($asking ?: null)) }}">
    <label class="bid-amount" for="bid-amount"><input id="bid-amount" type="text" @unless ($garage) required @endunless inputmode="decimal" enterkeyhint="go" data-check-text="Нужна цена" class="field-input nums" aria-label="Ваша цена" placeholder="Своя цена, ₽" data-bid-target="display" data-action="input->bid#input" value="{{ old('amount', $myBid?->amount ? \App\Support\Money::nums($myBid->amount) : ($asking ? \App\Support\Money::nums($asking) : '')) }}" autocomplete="off"><span class="bid-amount-cur">₽</span></label>
    @error('amount')<p class="mt-1.5 text-sm {{ $errors->has('low') ? 'text-urgent' : 'text-danger' }}">{{ $message }}</p>@enderror
    <p class="mt-1.5 text-sm text-danger" data-bid-target="error" hidden></p>
    @if ($asking)
        <div class="mt-2.5 flex flex-wrap gap-2">
            <button type="button" class="btn btn-s btn-quiet bid-quick tap-target-after nums" data-bid-target="quick" data-action="bid#set" data-bid-amount-param="{{ $asking }}">{{ \App\Support\Money::nums($asking) }}</button>
            @foreach ($discounts as $percent => $price)
                <button type="button" class="btn btn-s btn-quiet bid-quick tap-target-after" data-bid-target="quick" data-action="bid#set" data-bid-amount-param="{{ $price }}">−{{ $percent }}%</button>
            @endforeach
        </div>
    @endif
    <textarea name="comment" rows="1" class="field-input bid-note mt-5" placeholder="Комментарий" aria-label="Комментарий">{{ old('comment', $myBid?->comment) }}</textarea>
    @if ($wantExtra)<x-offer.bid-extra :offer="$offer" :my-bid="$myBid" class="mt-3"/>@endif
    {{ $note }}
    <button type="submit" class="btn btn-accent mt-3 w-full nums" data-bid-target="submit">@if ($myBid)Изменить@else<span>Подтвердить<span data-bid-target="sum"></span></span>@endif</button>
    @error('manager_id')<p class="mt-1.5 text-sm text-danger">{{ $message }}</p>@enderror
    @if ($garage || $staff)<x-offer.bid-choice :offer="$offer" :garage="$garage" :staff="$staff"/>@endif
</form>
@if ($myBid)
    <form method="post" action="{{ $withdraw }}" class="mt-2">@csrf<button type="submit" class="w-full py-2 text-sm text-ink-muted hover:text-danger" {{ \App\Offers\Warnings::html(\App\Offers\Warnings::BID_OFF, 'Да, отозвать', danger: true) }}>Отозвать</button></form>
@endif
@endif
