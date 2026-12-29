{{-- Шаг «Новая цена продажи» в «Ходе сделки» (`x-route.path`, 20.12.2026, `AskNewPrice`; владелец: «почему это всё отдельно, а не в ходе
     сделки, как на всех остальных шагах»): кусками слотов `x-route.who`, языком шага переоценки (`x-route.reprice-step`).
     `rows` — закупочная «прежняя → новая» и цена продажи с меткой «Ниже закупочной» (`x-offer.margin`), живые подтверждения резерва —
     «Кому отдать» (`x-offer.refuse-rows give`). Кто отказался — пройденным подпунктом шага (подпись входа `AskNewPrice`).
     `acts` — «Новая цена…» главной (шторка: цена не ниже закупочной, капсулы от закупочной, срок приёма и «Кому показывать»,
     `SetNewPrice`; вариант B макета `notes/mockups/reprice-step-2026-12-20.html`) и «Отказаться…» (те же «Вы уверены?», что в «Отказе
     от сделки»: письмо поставщику «не актуально» или без письма, `RefuseDeal::drop`). --}}
@props(['offer', 'part' => 'rows'])
@php
    use App\Offers\{BidState, Margin, Pricing, Reprice};
    use App\Support\Money;
    $n = $offer->number;
    $floor = (int) $offer->floor_price;
    $asking = (int) $offer->asking_price;
@endphp
@if ($part === 'rows')
    @php
        // Закупочная «было → стало» — последняя переоценка, что её подняла.
        $reprice = Reprice::where('offer_id', $offer->id)->where('state', Reprice::APPLIED)->where('to_price', $floor)->latest('decided_at')->first();
        $floorWas = $reprice && (int) $reprice->from_price !== $floor ? (int) $reprice->from_price : null;
    @endphp
    {{-- Парами «подпись сверху серым 13, значение 15» от края кружков шага, как его кнопки (20.12.2026, владелец выбрал «А, один край»
         по снимкам трёх вариантов; отступ под текст «Наш ход» давал два левых края). Прежняя закупочная серым и стрелка, как в
         `x-offer.price-head`; ниже закупочной — меткой `x-offer.margin`. --}}
    <div class="new-price-facts">
        <div><span class="new-price-label">Закупочная</span><span class="nums">@if ($floorWas)<span class="whitespace-nowrap text-ink-muted">{{ Money::nums($floorWas) }}&nbsp;→</span> @endif<span class="whitespace-nowrap">{{ Money::rub($floor) }}</span></span></div>
        @if ($asking)
            <div><span class="new-price-label">Цена продажи</span><span class="nums whitespace-nowrap">{{ Money::rub($asking) }}</span><x-offer.margin :m="Margin::of($asking, $floor)"/></div>
        @endif
    </div>
    @if ($offer->bids()->where('state', BidState::Active)->exists())
        <x-offer.refuse-rows :offer="$offer" give/>
    @endif
@else
    @php
        $deal = \App\Offers\Actions\RefuseDeal::lastRefused($offer);
        $paid = $deal && \App\Offers\Actions\RefuseDeal::supplierPaid($deal);
        $letter = '/work/mail/new?offer='.$n.'&template='.\App\Mail\Template::notActual()->id.'&refuse=1';
        // Подсказки цены — от закупочной вверх: до ровных 10 000 выше неё, +5 %, +10 %, +15 % (вверх до 10 000, как чипы
        // `ReturnToSale::hints`; разницы тут нет: прежняя цена ниже закупочной). Одна цена у двух — остаётся первая.
        $round = fn (float $v) => (int) (ceil(round($v, 2) / Pricing::HINT_STEP) * Pricing::HINT_STEP);
        $first = $round($floor + 1);
        $hints = array_unique([Money::nums($first) => $first] + collect([5, 10, 15])->mapWithKeys(fn ($p) => ['+'.$p.' %' => $round($floor * (100 + $p) / 100)])->all());
        $value = old('asking_price', Money::nums($first));
    @endphp
    <div class="step-main" data-controller="sheet">
        <button type="button" class="btn btn-s btn-accent w-full" data-action="sheet#open">Новая цена…</button>
        {{-- Сервер вернул ошибку (ниже закупочной, срок) — шторка открыта снова с вписанным. --}}
        <x-ui.sheet :id="'new-price-'.$n" title="Новая цена продажи" :open="old('_sheet') === 'new-price-'.$n">
            <form method="post" action="/offers/{{ $n }}/new-price" class="flex flex-col gap-4" data-price-guard="markdown" data-price-guard-offer="{{ $n }}" data-controller="new-price" data-new-price-floor-value="{{ $floor }}" data-put-scope>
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
    @unless ($paid)
        <div data-controller="refuse">
            <form method="post" action="/offers/{{ $n }}/refuse" data-refuse-target="form" hidden>@csrf</form>
            <button type="button" class="btn btn-s btn-quiet w-full" data-action="refuse#drop" data-refuse-url-param="{{ $letter }}" data-refuse-text-param="{{ \App\Offers\Warnings::DROP_CAR }}">Отказаться…</button>
        </div>
    @endunless
@endif
