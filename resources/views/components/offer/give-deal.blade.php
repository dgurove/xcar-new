{{-- «Отдать» в сделку (`Give`, 18.10.2026): кому и за сколько (без подтверждения — вписывают тут, по умолчанию цена
     продажи), деньги сделки формой `x-offer.money-form` (схема, сумма собственнику, вознаграждение), кто забирает ТС.
     С подтверждением — его принятие: кому и цена — из него; не выше закупочной — переспрашивает. Отдать другому —
     прежняя сделка отменится. Закупочную менеджера в сделке админ может поправить тут же (28.10.2026, `costEditable`). --}}
{{-- Из гаража («Передать… → В сделку», `GarageToDeal`, 19.11.2026): `cost` — закупочная гаражной с нашими расходами, `note` — своя
     строка, письма о покупке нет (`letter`). --}}
{{-- НДС поставщика не указан — спрашиваем «С НДС | Без НДС» без отметки (04.12.2026, владелец: «Спрашивать НДС», `vatAsk`): ответ
     пишется в предложение до `Give`, схема по умолчанию — от него. --}}
@props(['offer', 'bid' => null, 'prefix' => 'give', 'parallel' => false, 'cost' => null, 'note' => null, 'letter' => true])
@php
    use App\Offers\DealScheme;
    use App\Support\Money;
    $handOver = $offer->deal;
    $floor = $cost ?? $bid?->frozenCost() ?? $offer->floor_price;
    $under = $bid && $floor && $bid->amount !== null ? $floor - $bid->amount : null;
    $loss = $under !== null && $under >= 0;
    $amount = $bid?->amount ?? (Money::rubles(old('amount')) ?: $offer->asking_price);
    $editCost = (bool) auth()->user()?->isAdmin();
@endphp
<x-offer.money-form :action="$bid ? '/confirmations/'.$bid->id.'/accept' : '/offers/'.$offer->number.'/give'" :amount="$amount" :priced="! $bid" :cost="$floor" :cost-editable="$editCost" :supplier-cost="$offer->floor_price"
    :offer="$offer" :vat-ask="$offer->supplier_vat_source !== 'human' && ! $bid?->isGarage()" :scheme="DealScheme::choiceFor($offer->vendor?->deal_format, DealScheme::forOffer($offer))" :schemes="DealScheme::casesFor($offer->vendor, $offer)" :owner-price="$offer->owner_price"
    :letter="$letter && ! $parallel && ! $handOver" :fee="! $bid?->user->isSuperBuyer() && ! $bid?->isOurs()" :share="$bid?->isOurs() ? null : $bid?->user->deal_share" prefill :submit="$parallel ? 'Поручить' : ($handOver ? 'Отдать' : ($bid ? 'Принять' : 'Отдать'))" :id="$prefix.'-commission'"
    :headed="(bool) $bid" :note="$note ?? ($parallel ? $handOver?->buyer?->shortName().' остаётся в сделке, друг о друге они не узнают' : null)"
    :confirm="$loss ? 'Принять за '.Money::rub($bid->amount).' при закупочной '.Money::rub($floor).'? '.($under > 0 ? 'Это на '.Money::rub($under).' ниже закупочной' : 'Наценки нет') : null">
    <input type="hidden" name="to" value="deal">
    @if ($parallel)<input type="hidden" name="parallel" value="1">@endif
    @if ($loss && ! $editCost)<input type="hidden" name="loss" value="1">@endif
    @error('give')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
    @unless ($bid)
        <div class="flex flex-col gap-3">
            {{-- Покупатели с гаражом — тем же списком (25.11.2026): сделку продажи держит менеджер, выбор покупателя уводит на «В гараж» (`people:away`). --}}
            @php $hasBuyers = once(fn () => \App\Users\User::garageBuyers()->exists()); @endphp
            <x-people.pick name="manager_id" label="Кому" kind="manager" title="Кому" placeholder="Выбрать менеджера" required search away="buyer"
                :people="\App\Support\People::interestedFirst(\App\Support\People::holders($hasBuyers ? ($offer->garageToBuyer() ? true : 'у этого поставщика нельзя') : false, 'только в гараж'), $offer)"/>
            <x-ui.field name="amount" label="Цена подтверждения, ₽" :value="$amount ? Money::nums($amount) : null" :id="$prefix.'-amount'" required
                data-commission-target="price" data-action="input->commission#input"/>
        </div>
    @endunless
    {{-- Остаток после вознаграждения — «в счёт | ссылкой» той же шкалой, что в окне денег сделки (18.12.2026, владелец по шторке
         «Принять» Р.О.С.: «почему тут не отображается шкала?»); у ПРАЙМ / Р.О.С., схему шкала берёт из формы. Параллельная — на
         деньгах главной, гаражная — своими. --}}
    @unless ($parallel || $bid?->isGarage())
        <x-slot:after>
            <x-deal.invoice-split :offer="$offer" :cost="$floor" :sum="$amount" :id="$prefix.'-split'"/>
        </x-slot:after>
    @endunless
    {{-- Параллельной ТС не забирают: вывоз — у главной. Внизу, над кнопками (07.12.2026, макет владельца). --}}
    @unless ($parallel)
        <x-slot:pick>
            @if ($handOver && $note === null)<x-offer.give-previous :offer="$offer"/>@endif
            <x-offer.pickup-choice :offer="$offer" :manager="$bid?->isOurs() ? null : $bid?->user"/>
        </x-slot:pick>
        <x-slot:keep>
            <x-offer.keep-selling :offer="$offer" :prefix="$prefix"/>
        </x-slot:keep>
    @endunless
</x-offer.money-form>
