{{-- Шаг «Новая цена продажи» плашкой окна и страницы машины (20.12.2026, `AskNewPrice`; владелец выбрал вариант B по макету
     `notes/mockups/reprice-step-2026-12-20.html`): кто отказался и когда, закупочная «было → стало», цена продажи с «в минус», две
     кнопки — «Новая цена…» (шторка: цена не ниже закупочной, капсулы от закупочной, срок приёма и «Кому показывать», `SetNewPrice`) и
     «Отказаться…» (те же «Вы уверены?», что в «Отказе от сделки»: письмо поставщику «не актуально» или без письма, `RefuseDeal::drop`).
     Живые подтверждения резерва — строками «Кому отдать» над кнопками. --}}
@props(['offer'])
@php
    use App\Offers\{BidState, Margin, Reprice, RepriceAsk};
    use App\Support\Money;
    $n = $offer->number;
    $floor = (int) $offer->floor_price;
    $asking = (int) $offer->asking_price;
    // Кто отказался: сделка, отменённая отказом не раньше шага (`RefuseDeal::lastRefused`); подъём закупочной без отказа — строки нет.
    $deal = \App\Offers\Actions\RefuseDeal::lastRefused($offer);
    $deal = $deal?->buyer && $deal->cancelled_at && $deal->cancelled_at->gte($offer->new_price_at->copy()->subMinutes(5)) ? $deal : null;
    $declined = $deal && RepriceAsk::where('deal_id', $deal->id)->where('state', RepriceAsk::DECLINED)->exists();
    $why = $declined ? 'Не беру по новой цене' : ($deal?->close_note ?: 'Отказался');
    // Закупочная «было → стало» — последняя переоценка, что её подняла.
    $reprice = Reprice::where('offer_id', $offer->id)->where('state', Reprice::APPLIED)->where('to_price', $floor)->latest('decided_at')->first();
    $floorWas = $reprice && (int) $reprice->from_price !== $floor ? (int) $reprice->from_price : null;
    $hasBids = $offer->bids()->where('state', BidState::Active)->exists();
    $letter = '/work/mail/new?offer='.$n.'&template='.\App\Mail\Template::notActual()->id.'&refuse=1';
    $paid = $deal && \App\Offers\Actions\RefuseDeal::supplierPaid($deal);
    // Подсказки цены — от закупочной вверх: до ровных 10 000 выше неё, +5 %, +10 %, +15 % (до тысячи вверх).
    $round = fn (float $v, int $step) => (int) (ceil($v / $step) * $step);
    $first = $round($floor + 1, 10000);
    $hints = [Money::nums($first) => $first] + collect([5, 10, 15])->mapWithKeys(fn ($p) => ['+'.$p.' %' => $round($floor * (100 + $p) / 100, 1000)])->all();
    $value = old('asking_price', Money::nums($first));
@endphp
<div>
    <h2 class="flex items-baseline gap-2 text-base">Новая цена продажи <span class="nums ml-auto text-sm font-normal text-ink-muted">{!! \App\Support\Ago::html($offer->new_price_at, true, words: false) !!}</span></h2>
</div>
@if ($deal)
    <div class="flex items-center gap-2.5">
        <x-ui.avatar :user="$deal->buyer" :size="28"/>
        <span class="min-w-0 flex-1"><span class="block">{{ $deal->buyer->shortName() }}</span><span class="block text-sm text-ink-muted">{{ $why }}</span></span>
    </div>
@endif
<div class="flex flex-col gap-2">
    <div><span class="block text-sm text-ink-muted">Закупочная</span><span class="nums">@if ($floorWas)<span class="text-ink-muted">{{ Money::nums($floorWas) }} →</span> @endif{{ Money::rub($floor) }}</span></div>
    @if ($asking)
        <div><span class="block text-sm text-ink-muted">Цена продажи</span><span class="nums">{{ Money::rub($asking) }}</span>@if (Margin::below($asking, $floor))<span class="nums ml-1.5 text-sm text-danger">в минус {{ Money::nums($floor - $asking) }}</span>@endif</div>
    @endif
</div>
@if ($hasBids)
    <x-offer.refuse-rows :offer="$offer" give/>
@endif
<div class="flex gap-2" data-controller="sheet">
    <button type="button" class="btn btn-s btn-accent min-w-0 flex-1" data-action="sheet#open">Новая цена…</button>
    @unless ($paid)
        <div class="flex min-w-0 flex-1" data-controller="refuse">
            <form method="post" action="/offers/{{ $n }}/refuse" data-refuse-target="form" hidden>@csrf</form>
            <button type="button" class="btn btn-s btn-quiet min-w-0 flex-1" data-action="refuse#drop" data-refuse-url-param="{{ $letter }}" data-refuse-text-param="{{ \App\Offers\Warnings::DROP_CAR }}">Отказаться…</button>
        </div>
    @endunless
    {{-- Сервер вернул ошибку (ниже закупочной, срок) — шторка открыта снова с вписанным. --}}
    <x-ui.sheet :id="'new-price-'.$n" title="Новая цена продажи" :open="old('_sheet') === 'new-price-'.$n">
        <form method="post" action="/offers/{{ $n }}/new-price" class="flex flex-col gap-4" data-controller="new-price" data-new-price-floor-value="{{ $floor }}" data-put-scope>
            @csrf
            <input type="hidden" name="_sheet" value="new-price-{{ $n }}">
            <div class="flex flex-col gap-2">
                <label class="bid-field bid-amount" for="new-price-{{ $n }}-amount"><input id="new-price-{{ $n }}-amount" name="asking_price" type="text" required inputmode="decimal" autocomplete="off" class="field-input nums" aria-label="Цена продажи"
                    data-controller="digits" data-action="input->digits#format input->new-price#update" data-new-price-target="input" value="{{ $value }}"><span class="bid-field-cur bid-amount-cur">₽</span></label>
                @error('asking_price')<span class="field-error">{{ $message }}</span>@enderror
                <span class="field-error" data-new-price-target="error" hidden>Ниже закупочной {{ Money::rub($floor) }}</span>
                <p class="nums text-sm text-ink-muted" data-new-price-target="note">закупочная {{ Money::nums($floor) }}@if ($asking), было {{ Money::nums($asking) }}@endif</p>
            </div>
            <div class="scroll-row flex gap-2">
                @foreach ($hints as $label => $price)
                    <button type="button" class="btn btn-s btn-quiet bid-quick tap-target-after nums" data-controller="put" data-action="put#set" data-put-value-param="{{ Money::nums($price) }}" data-put-name-param="asking_price" data-put-keep-param="true" data-new-price-target="quick" data-amount="{{ $price }}">{{ $label }}</button>
                @endforeach
            </div>
            <x-audience.field :value="$offer->audience_rules ? json_encode($offer->audience_rules) : ''" :rules="\App\Offers\AudienceRules::of($offer)" inline>
                <x-slot:end><x-offer.close-field :offer="$offer" :id="'new-price-close-'.$n" :value="old('bids_close_at')" label="Конец приёма"/></x-slot:end>
            </x-audience.field>
            <x-ui.sheet-foot type="submit" variant="primary" class="nums" data-new-price-target="submit"><span>Выставить<span data-new-price-target="sum"></span></span></x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
