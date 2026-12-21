{{-- «Передать…» машину из гаража (19.11.2026): «В гараж» — другому держателю в той же сделке (`HandOverGarage`): «Покупателю»
     (покупатель с гаражом, его цена — счёт ПРАЙМ), «Менеджеру» или «Себе»; «В сделку» — обычной сделкой менеджеру, в том числе
     тому же (`GarageToDeal`): форма «Отдать → В сделку», закупочная — гаражной с нашими расходами. Открывают пункт «⋯» и
     нажатие на плашку держателя событием garage-holder-{номер}:open. Поля спрятанного варианта reveal выключает. --}}
@props(['offer', 'car'])
@php
    use App\Garage\Actions\GarageToDeal;
    use App\Support\Money;
    $n = $offer->number;
    $id = 'garage-holder-'.$n;
    $hasBuyers = once(fn () => \App\Users\User::garageBuyers()->exists());
    $toBuyer = $hasBuyers && $offer->garageToBuyer();
    $options = array_filter(['buyer' => $toBuyer ? 'Покупателю' : null, 'manager' => 'Менеджеру', 'self' => $car->manager_id ? 'Себе' : null]);
    // «Кому» — один список (25.11.2026, как «Отдать → В гараж»): менеджеры, покупатели с гаражом, «Себе»; ничего не выбрано — менеджеру.
    $whom = old('whom', 'manager');
    $holders = \App\Support\People::holders($hasBuyers ? ($toBuyer ? true : 'у этого поставщика нельзя') : false);
    $dealBlocked = GarageToDeal::blocked($car);
    $cost = GarageToDeal::cost($car);
    $ours = $car->spent(\App\Garage\Payer::Xcar);
    $way = old('to') === 'deal' ? 'deal' : 'garage';
    // Тот же держатель выбран, пока ТС едет и денег не было (`HandOverGarage::repayable`): ему меняют вывоз и пишут сообщение.
    // Кто платит поставщику не спрашиваем (03.12.2026, владелец: «выбора Мы / менеджер быть не должно») — `Offer::garagePayerFor`.
    $repay = \App\Garage\Actions\HandOverGarage::repayable($car);
    $keep = $repay && $car->manager && ! $car->manager->holdsAsBuyer() ? $car->manager : null;
    // Строками, как `.fields` (03.12.2026, владелец выбрал вариант Б: «слева подписи приглушённые, справа значения нормальные»):
    // Кому, Где ТС, Когда, Везёт, Сообщение; ниже — что изменится (`HandOverGarage::effects`).
    $t = \App\Logistics\Transport::openFor($offer);
    $carries = ! $offer->pickedUp() || $offer->onPark();
    $whereNow = old('where', $offer->onPark() ? 'park' : 'owner');
    $pickNow = old('pickup', match (true) {
        $t && $t->channel === \App\Logistics\Channel::Manager && $car->manager_id && $t->executor_id === $car->manager_id => 'manager',
        $t && ($t->channel || ! $t->undecided) => 'us',
        default => 'later',
    });
    $effects = \App\Garage\Actions\HandOverGarage::effects($car);
    // С кем сейчас и сколько: этап гаража и время у держателя (с последней передачи, иначе с начала гаража).
    $since = \App\Offers\OfferEvent::where('offer_id', $offer->id)->where('type', \App\Offers\OfferEventType::Garage)
        ->where('payload->do', 'holder')->latest('id')->value('created_at');
    $since = $since ? \Illuminate\Support\Carbon::parse($since) : $car->created_at;
@endphp
<div class="contents" data-controller="sheet give-to" data-action="{{ $id }}:open@window->sheet#open people:away->give-to#garage">
    <x-ui.sheet :id="$id" title="Передать" tall>
        <div class="mb-4 flex flex-wrap items-center gap-1.5">
            <span class="tag">{{ $offer->titleWithYear() }}</span>
            <span class="text-sm text-ink-muted">сейчас: {{ $car->manager?->shortName() ?? 'взяли под себя' }}, {{ mb_strtolower($car->state->label()) }}@if ($since), {{ \App\Support\Ago::since($since) }}@endif</span>
        </div>
        <div class="flex flex-col gap-4" data-controller="reveal">
            <x-ui.segment name="_way" :options="['garage' => 'В гараж', 'deal' => 'В сделку']" :value="$way" pick/>
            <div data-reveal-target="pane" data-reveal-key="garage" @if ($way !== 'garage') hidden @endif>
                <form method="post" action="/offers/{{ $n }}/garage-holder" class="hand-over flex flex-col gap-4" data-controller="reveal give-to" data-action="people:picked->give-to#whom" data-give-to-current-value="{{ $car->manager_id }}" @if ($car->manager_id && (string) old('manager_id', $keep?->id) === (string) $car->manager_id) data-same @endif>
                    @csrf
                    @error('holder')<x-ui.flash tone="danger">{{ $message }}</x-ui.flash>@enderror
                    <div hidden><x-ui.segment name="whom" :options="$options" :value="$whom" pick/></div>
                    <div class="fields">
                        <x-people.pick name="manager_id" label="Кому" kind="manager" :people="$holders" title="Кому" placeholder="Выбрать" search
                            :none="$car->manager_id ? 'Себе' : null" none-holder="self" :none-chosen="$whom === 'self'" :value="old('manager_id', $keep?->id)"/>
                        @if ($toBuyer)
                            <div class="contents" data-reveal-target="pane" data-reveal-key="buyer" @if ($whom !== 'buyer') hidden @endif>
                                <x-ui.field name="buyer_price" label="Цена для покупателя, ₽" :value="old('buyer_price', $car->buyer_price ?? $offer->asking_price)" :id="$id.'-price'" required/>
                            </div>
                        @endif
                        @if ($carries)
                            <div class="field">
                                <label class="field-label" for="{{ $id }}-where">Где ТС</label>
                                <select id="{{ $id }}-where" name="where" class="field-input">
                                    <option value="owner" @selected($whereNow === 'owner')>У страховой</option>
                                    @if ($offer->onPark())<option value="park" @selected($whereNow === 'park')>{{ $offer->parkVehicle?->yard?->label() ?? 'На нашей стоянке' }}</option>@endif
                                    <option value="arrived" @selected($whereNow === 'arrived')>Уже вывезли</option>
                                </select>
                            </div>
                            <div class="hand-when">
                                <x-ui.field name="arrived_at" :id="$id.'-when'" label="Когда" type="datetime-local" :value="old('arrived_at', now()->format('Y-m-d\TH:i'))" :max="now()->format('Y-m-d\TH:i')"/>
                            </div>
                            <div class="field hand-carry">
                                <label class="field-label" for="{{ $id }}-pickup">Везёт</label>
                                <select id="{{ $id }}-pickup" name="pickup" class="field-input">
                                    <option value="later" @selected($pickNow === 'later')>Не определено</option>
                                    <option value="manager" @selected($pickNow === 'manager') data-give-to-target="carrierName">{{ $keep ? $keep->shortName().' сам' : 'Сам' }}</option>
                                    <option value="us" @selected($pickNow === 'us')>Логистика</option>
                                </select>
                            </div>
                        @endif
                        <div class="hand-note">
                            <x-ui.field name="note" :id="$id.'-note'" label="Сообщение" type="textarea" placeholder="Необязательно, уйдёт в чат машины" :value="old('note')" rows="2"/>
                        </div>
                    </div>
                    @if ($effects)
                        <ul class="hand-effects">
                            @foreach ($effects as [$icon, $line])
                                <li><x-ui.icon :name="$icon" class="size-4 shrink-0"/>{{ $line }}</li>
                            @endforeach
                        </ul>
                    @endif
                    <x-ui.sheet-foot type="submit" variant="primary"><span class="hand-go">Передать</span><span class="hand-save">Сохранить</span></x-ui.sheet-foot>
                </form>
            </div>
            <div data-reveal-target="pane" data-reveal-key="deal" @if ($way !== 'deal') hidden @endif>
                @if ($dealBlocked)
                    <x-ui.flash tone="danger">{{ $dealBlocked }}</x-ui.flash>
                @else
                    <x-offer.give-deal :offer="$offer" :prefix="$id.'-deal'" :cost="$cost" :letter="false"
                        :note="'Из гаража'.($car->manager ? ' '.$car->manager->shortName() : '').($ours > 0 ? ', в закупочной наши расходы '.Money::rub($ours) : '')"/>
                @endif
            </div>
        </div>
    </x-ui.sheet>
</div>
