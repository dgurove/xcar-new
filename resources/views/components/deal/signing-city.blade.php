{{-- Город подписания договора у поставщика (25.11.2026, владелец: у Альфы по записи только в Москве, в остальных городах приходят в
     рабочее время без записи; «на этапе, когда прикладывают документ об оплате, обязательное указание города, без него чек не
     отправляется»; вариант А макетов): «1 Где будет подписание договора?» чипами — Москва, город, где стоит ТС, уже выбранный, «Другой
     город…» (шторка с поиском по справочнику) — выбор сразу отправляется (`SetSigningCity`). Выбран — галка и строка, что это значит.
     `step` — номер в паре «1 город / 2 документ об оплате» блока оплаты; без него — строкой шага подписания. `action` — куда слать,
     `search` — поиск городов (сайт — свой адрес сделки, CRM — справочник).
     Город выбран — одной строкой «Подписание: Брянск / без записи, в рабочее время ›», выбор — шторкой (07.12.2026, владелец: «почему
     тут выбор города, если город выбран, или он не выбран, ничего не понимаю»); чипами — пока не выбран. --}}
{{-- `short` — ниже на той же странице дни подписания со своим пояснением (11.12.2026): под Москвой второй строки нет, без повтора.
     `plain` — в шаге менеджера на сайте (11.12.2026, владелец: «не круглую иконку, а просто иконку гео, чтобы выровнять „Указать…“ с
     „Подписание…“», «заполненным и более прозрачным»): значок 24 без подложки в той же сетке, что шапка шага (`x-deal.turn-head`). --}}
@props(['deal', 'action', 'search', 'step' => null, 'short' => false, 'plain' => false])
@php
    $moscow = \App\Park\City::main();
    $chosen = $deal->signingCity;
    $here = $deal->offer?->settlement;
    $chips = collect([
        $moscow ? ['id' => $moscow, 'name' => 'Москва', 'note' => null] : null,
        $here && $here->id !== $moscow ? ['id' => $here->id, 'name' => $here->name, 'note' => 'где ТС'] : null,
        $chosen && $chosen->id !== $moscow && $chosen->id !== $here?->id ? ['id' => $chosen->id, 'name' => $chosen->name, 'note' => null] : null,
    ])->filter()->values();
    $sheet = 'signing-city-'.$deal->id.($step ? '-s' : '');
@endphp
@if ($chosen && ! ($errors ?? null)?->has('settlement_id'))
    <div {{ $attributes->class(['signing-city-line contents']) }} data-controller="sheet">
        @if ($plain)
            <button type="button" data-action="sheet#open" class="signing-city-plain {{ $attributes->get('class') }}">
                <svg class="size-6 shrink-0 text-ink-dim" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" fill-rule="evenodd" d="M12 2a8 8 0 0 0-8 8c0 5 5.5 10.2 7.4 11.8a1 1 0 0 0 1.2 0C14.5 20.2 20 15 20 10a8 8 0 0 0-8-8Zm0 5a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z"/></svg>
                <span class="min-w-0 flex-1"><span class="block">Подписание: {{ $chosen->name }}</span>@if (! ($short && $deal->signsByAppointment()))<span class="block text-sm text-ink-muted">{{ \App\Offers\Signing::cityMeans($deal) }}</span>@endif</span>
                <x-ui.icon name="chevron-right" class="size-4 shrink-0 text-ink-dim"/>
            </button>
        @else
            <x-route.task-row icon="map-pin">
                Подписание: {{ $chosen->name }}
                @if (! ($short && $deal->signsByAppointment()))
                    <x-slot:sub>{{ \App\Offers\Signing::cityMeans($deal) }}</x-slot:sub>
                @endif
            </x-route.task-row>
        @endif
        <x-ui.sheet :id="$sheet.'-pick'" title="Город подписания">
            @include('deals.signing-city-pick')
        </x-ui.sheet>
    </div>
@else
<div {{ $attributes->class(['signing-city']) }}>
    @include('deals.signing-city-pick')
</div>
@endif
