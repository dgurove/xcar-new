{{-- «Отдать» в гараж (`Give`, 18.10.2026) — по сценарию (19.10.2026, владелец: «если мы под себя берём, то о каком менеджере
     речь — непонятно»): сначала «Кому» — «Менеджеру» или «Себе». Менеджеру: кто, кто платит поставщику (выбор — только где
     он есть: у Совкомбанка и без гаражной ветки платит менеджер, `Offer::garagePayerFixed`), вознаграждение менеджеру у «платит менеджер»
     (у Совкомбанка доли нет — нашу часть даёт продажа), где ТС и кто везёт (`x-offer.pickup-choice`). Себе — платим мы, ТС
     у страховой (везёт логистика) или уже у нас: про менеджера ничего. С подтверждением «В гараж» — его принятие: кому — из
     него, «Себе» нет. Вкладка «В гараж» листа «Отдать» (`x-offer.give-sheet`). Поля спрятанного сценария reveal
     выключает — в запрос уходит только выбранное. «Покупателю» (20.10.2026) — покупатель или супер-покупатель с гаражом по
     тумблеру: поставщику платим мы, вместо «кто платит» — его цена (по умолчанию цена продажи), закупочной он не видит; так
     же при принятии гаражного подтверждения супер-покупателя. Есть, пока такие люди есть и поставщику можем платить мы.
     С 25.11.2026 «Кому» — один список (`People::holders`: менеджеры, покупатели с гаражом группами, «Себе» первой строкой), а
     не сегмент «Менеджеру | Покупателю | Себе»: Ананьева искали среди менеджеров. Где покупателю нельзя — строки серым с
     причиной. Выбор ставит скрытое радио `whom` (`give_to_controller`), оно — поля своего вида. --}}
@props(['offer', 'bid' => null, 'prefix' => 'give'])
@php
    $branch = ! $offer->garagePayerFixed();
    $handOver = $offer->deal;
    $whom = $bid ? 'manager' : old('whom', 'manager');
    $managerName = $bid?->user?->shortName() ?? 'Менеджер';
    $buyerBid = (bool) $bid?->user?->holdsAsBuyer();
    $hasBuyers = ! $bid && once(fn () => \App\Users\User::garageBuyers()->exists());
    $toBuyer = $hasBuyers && $offer->garageToBuyer();
    // «Кому» одним списком (25.11.2026): менеджеры, покупатели с гаражом и «Себе»; выбор ставит скрытое `whom`.
    $current = $handOver?->isGarage() ? $handOver->buyer : null;
    if (! $bid && ! old('whom') && $handOver?->isGarage()) {
        $whom = $current ? ($current->holdsAsBuyer() ? 'buyer' : 'manager') : 'self';
    }
    $holders = \App\Support\People::holders($hasBuyers ? ($toBuyer ? true : 'у этого поставщика нельзя') : false);
@endphp
<form method="post" action="{{ $bid ? '/confirmations/'.$bid->id.'/accept' : '/offers/'.$offer->number.'/give' }}" {{ $attributes->class(['give-garage flex flex-col gap-4']) }} data-controller="reveal give-to" data-action="people:picked->give-to#whom">
    @csrf<input type="hidden" name="to" value="garage">
    @error('give')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
    @unless ($bid)
        {{-- Вид выбранного — скрытым радио: по нему `reveal` и CSS (`.give-garage`) показывают свои поля. --}}
        <div hidden><x-ui.segment name="whom" :options="array_filter(['manager' => 'Менеджеру', 'buyer' => $toBuyer ? 'Покупателю' : null, 'self' => 'Себе'])" :value="$whom" pick/></div>
        <x-people.pick name="manager_id" label="Кому" kind="manager" :people="$holders" title="Кому" placeholder="Кому отдаём" search
            none="Себе" none-holder="self" :none-chosen="$whom === 'self'" :value="old('manager_id', $current?->id)"/>
    @endunless
    @if ($toBuyer)
        <div class="flex flex-col gap-3" data-reveal-target="pane" data-reveal-key="buyer" @if ($whom !== 'buyer') hidden @endif>
            <x-ui.field name="buyer_price" label="Цена для покупателя, ₽" :value="old('buyer_price', $offer->asking_price)" :id="$prefix.'-garage-buyer-price'" required/>
        </div>
    @endif
    <div class="flex flex-col gap-4" data-reveal-target="pane" data-reveal-key="manager" @if ($whom !== 'manager') hidden @endif>
        @if ($buyerBid)
            <div class="flex flex-col gap-3">
                <x-ui.field name="buyer_price" label="Цена для покупателя, ₽" :value="old('buyer_price', $offer->asking_price)" :id="$prefix.'-garage-buyer-price'" required/>
            </div>
        @elseif ($branch)
            <x-garage.payer-choice :offer="$offer" :deal="$handOver?->isGarage() ? $handOver : null" :manager="$managerName" :prefix="$prefix"/>
        @endif
    </div>
    {{-- Где ТС и кто везёт — один кусок на оба сценария: «Себе» — «Уже у нас» и без «Везёт» (только логистика), CSS по
         выбранному «Кому» (`.give-garage`). --}}
    <x-offer.pickup-choice :offer="$offer" garage :manager="$bid?->user"/>
    {{-- У гаражной строки об отмене нет (13.11.2026): тому же менеджеру чаще меняют условия гаража, а не отбирают машину. --}}
    @if ($handOver && ! $handOver->isGarage())<p class="text-sm text-ink-muted">{{ $handOver->buyer ? 'Сделка с '.$handOver->buyer->shortName().' отменится' : 'Прежняя сделка отменится' }}</p>@endif
    <x-offer.keep-selling :offer="$offer" :prefix="$prefix.'-garage'"/>
    <x-offer.give-foot :offer="$offer" :letter="! $handOver" :label="$handOver?->isGarage() ? 'Сохранить' : ($handOver ? 'Отдать' : 'В гараж')"/>
</form>
