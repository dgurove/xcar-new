{{-- Лист «Отдать» (18.10.2026, владелец: «договорились с Романом — отдать ему без публикации»; `Give`): кому, куда — «В
     сделку» ценой подтверждения (и без цены продажи, нужна закупочная) или «В гараж», деньги и вывоз. Без подтверждения — открывается
     событием give-{номер}:open (пункт «Действий» карточки и «···» редактора), шторка стоит вне меню: поповер прячет
     вложенное. С подтверждением — «Принять» / «Отдать» у его строки (кнопка — слот): куда, кому и цена — из него. --}}
@props(['offer', 'bid' => null])
@php
    $n = $offer->number;
    $id = $bid ? 'give-bid-'.$bid->id : 'give-'.$n;
    $handOver = (bool) $offer->deal;
    // «В сделку» — и без цены продажи (12.11.2026, начальник): цену подтверждения вписывают тут же; нет ни закупочной, ни цены
    // продажи — только гараж (`Give::check`).
    $deal = (bool) ($offer->floor_price || $offer->asking_price);
    // У сделки покупателя — два пути (07.11.2026, начальник): передать полностью (прежняя отменится) или поручить
    // параллельно (прежняя остаётся, никто не знает о другом, `Parallels`).
    // Гаражную открывают на «В гараж» (13.11.2026): её меняют, а не переводят в сделку.
    $to = old('to', $handOver && $offer->deal->isGarage() ? 'garage' : 'deal');
    $twoWays = $handOver && $bid && ! $bid->isGarage() && ! $bid->isOurs() && ! $offer->deal->isGarage() && ! $offer->deal->isAuction();
    $title = match (true) {
        $twoWays => 'Отдать',
        // Гаражная, что ещё едет (13.11.2026): чаще всего тому же менеджеру меняют, кто платит поставщику.
        $handOver && $offer->deal->isGarage() => 'Изменить гараж',
        $handOver => 'Отдать другому',
        $bid?->isGarage() => 'Отдать в гараж',
        (bool) $bid => 'Принять подтверждение',
        default => 'Отдать',
    };
@endphp
{{-- С подтверждением — и событием give-bid-{id}:open (главная кнопка шторки строки подтверждения, 19.11.2026). --}}
<div class="contents" data-controller="sheet give-to" data-action="{{ $bid ? 'give-bid-'.$bid->id : 'give-'.$n }}:open@window->sheet#open people:away->give-to#garage">
    {{ $slot }}
    {{-- «За менеджера: согласен» открывает её сразу (`Admin\BidController::answerCounter`). --}}
    <x-ui.sheet :id="$id" :title="$title" tall :open="session('open_sheet') === $id">
        {{-- Отдают из «Отказ от сделки…» и сервер вернул ошибку (03.12.2026): причина — снова с формой (`refuse_controller`). --}}
        @if (old('_sheet') === $id && filled(old('refuse.why')))
            <template data-refuse-old data-why="{{ old('refuse.why') }}" data-note="{{ old('refuse.note') }}" data-say="{{ old('refuse.say') }}"></template>
        @endif
        {{-- Шапка подтверждения (07.12.2026, макет владельца): кто и какая машина слева, сумма справа — главным числом. --}}
        @if ($bid)
            <div class="give-head">
                @if ($bid->isOurs())<x-chat.avatar :size="40"/>@else<x-ui.avatar :user="$bid->user" :size="40"/>@endif
                <div class="min-w-0 flex-1">
                    <div class="truncate">{{ $bid->isOurs() ? \App\Offers\Bid::OURS : $bid->user->name }}</div>
                    <div class="give-head-sub"><span class="truncate">{{ $offer->titleWithYear() }}</span>
                        {{-- Срок обязывающего горит (19.10.2026): решать и платить поставщику — до него. --}}
                        <x-offer.binding :offer="$offer" aside :pop="false"/>
                    </div>
                </div>
                @if ($bid->amount !== null)
                    <div class="nums whitespace-nowrap">{{ \App\Support\Money::rub($bid->amount) }}</div>
                @endif
            </div>
        @else
            <div class="mb-4 flex flex-wrap items-center gap-1.5"><span class="tag">{{ $offer->titleWithYear() }}</span>
                {{-- Срок обязывающего горит (19.10.2026): решать и платить поставщику — до него. --}}
                <x-offer.binding :offer="$offer" aside :pop="false"/>
            </div>
        @endif
        @if ($twoWays)
            <div class="flex flex-col gap-4" data-controller="reveal">
                <x-ui.segment name="_how" :options="['full' => 'Полностью', 'parallel' => 'Параллельно']" :value="old('parallel') ? 'parallel' : 'full'" pick/>
                <div data-reveal-target="pane" data-reveal-key="full" @if (old('parallel')) hidden @endif>
                    <x-offer.give-deal :offer="$offer" :bid="$bid" :prefix="$id"/>
                </div>
                <div data-reveal-target="pane" data-reveal-key="parallel" @unless (old('parallel')) hidden @endunless>
                    <x-offer.give-deal :offer="$offer" :bid="$bid" :prefix="$id.'-par'" parallel/>
                </div>
            </div>
        @elseif ($bid)
            @if ($bid->isGarage())
                <x-offer.give-garage :offer="$offer" :bid="$bid" :prefix="$id"/>
            @else
                <x-offer.give-deal :offer="$offer" :bid="$bid" :prefix="$id"/>
            @endif
        @else
            <div class="flex flex-col gap-4" @if ($deal) data-controller="reveal" @endif>
                @if ($deal)
                    <x-ui.segment name="_to" :options="['deal' => 'В сделку', 'garage' => 'В гараж']" :value="$to" pick/>
                    <div data-reveal-target="pane" data-reveal-key="deal" @if ($to === 'garage') hidden @endif>
                        <x-offer.give-deal :offer="$offer" :prefix="$id"/>
                    </div>
                @endif
                <div data-reveal-target="pane" data-reveal-key="garage" @if ($deal && $to !== 'garage') hidden @endif>
                    <x-offer.give-garage :offer="$offer" :prefix="$id"/>
                </div>
            </div>
        @endif
    </x-ui.sheet>
</div>
