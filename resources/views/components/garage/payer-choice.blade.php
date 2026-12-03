{{-- «Платит поставщику» гаражной: «Мы» или менеджер, у «платит менеджер» — вознаграждение менеджеру (`x-deal.reward-split`,
     в форму — «нам по ссылке» `share`). Один кусок на «Отдать → В гараж» (`x-offer.give-garage`) и «Передать → В гараж»
     (`x-garage.hand-over-sheet`, 03.12.2026, владелец: «„Отдать“ и „Передать“ объединить»). У Совкомбанка плательщик
     зафиксирован (`Offer::garagePayerFixed`) — куска не ставят. `deal` — нынешняя гаражная: её плательщик и доля выбраны. --}}
@props(['offer', 'deal' => null, 'manager' => 'Менеджер', 'prefix' => 'give'])
@php
    $chosen = old('payer', $deal?->garage_payer?->value ?? 'us');
@endphp
<div class="flex flex-col gap-4" data-controller="reveal">
    <div class="flex flex-col gap-1.5">
        <span class="field-label">Платит поставщику</span>
        <div class="flex flex-wrap gap-2">
            @foreach (\App\Garage\GaragePayer::cases() as $payer)
                <label class="choice"><input type="radio" name="payer" value="{{ $payer->value }}" @checked($chosen === $payer->value) data-action="reveal#pick"><span>{{ $payer === \App\Garage\GaragePayer::Manager ? $manager : $payer->label() }}</span></label>
            @endforeach
        </div>
    </div>
    @unless ($offer->vendor?->isCommission())
        <div class="flex flex-col gap-3" data-reveal-target="pane" data-reveal-key="manager" @if ($chosen !== 'manager') hidden @endif>
            {{-- Вознаграждение менеджеру (16.11.2026, владелец: «мы всегда писали вознаграждение менеджеру»; «Наша доля» с 05.10 —
                 поле со стороны наших денег): ползунком, суммой или процентом от разницы — цена продажи минус закупочная. Цены
                 продажи нет — одно поле «Услуги подбора». --}}
            @php
                $gCost = $deal && $deal->cost !== null ? (int) $deal->cost : $offer->floor_price;
                $gShare = old('share', $deal?->share);
            @endphp
            <x-deal.reward-split name="share" mode="ours" :id="$prefix.'-garage-share'" :value="$gShare === null || $gShare === '' ? null : \App\Support\Money::rubles((string) $gShare)"
                :margin="$offer->asking_price && $gCost ? (int) $offer->asking_price - (int) $gCost : null"/>
        </div>
    @endunless
</div>
