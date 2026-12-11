{{-- Город подписания договора у поставщика (25.11.2026, владелец: у Альфы по записи только в Москве, в остальных городах приходят в
     рабочее время без записи; «на этапе, когда прикладывают документ об оплате, обязательное указание города, без него чек не
     отправляется»; вариант А макетов): «1 Где будет подписание договора?» чипами — Москва, город, где стоит ТС, уже выбранный, «Другой
     город…» (шторка с поиском по справочнику) — выбор сразу отправляется (`SetSigningCity`). Выбран — галка и строка, что это значит.
     `step` — номер в паре «1 город / 2 документ об оплате» блока оплаты; без него — строкой шага подписания. `action` — куда слать,
     `search` — поиск городов (сайт — свой адрес сделки, CRM — справочник).
     Город выбран — одной строкой «Подписание: Брянск / без записи, в рабочее время ›», выбор — шторкой (07.12.2026, владелец: «почему
     тут выбор города, если город выбран, или он не выбран, ничего не понимаю»); чипами — пока не выбран. --}}
{{-- `short` — ниже на той же странице дни подписания со своим пояснением (11.12.2026): под Москвой коротко «По записи», без повтора. --}}
@props(['deal', 'action', 'search', 'step' => null, 'short' => false])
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
        <x-route.task-row icon="map-pin">
            Подписание: {{ $chosen->name }}
            <x-slot:sub>{{ $short && $deal->signsByAppointment() ? 'По записи' : \App\Offers\Signing::cityMeans($deal) }}</x-slot:sub>
        </x-route.task-row>
        <x-ui.sheet :id="$sheet.'-pick'" title="Город подписания">
            @include('deals.signing-city-pick')
        </x-ui.sheet>
    </div>
@else
<div {{ $attributes->class(['signing-city']) }}>
    @include('deals.signing-city-pick')
</div>
@endif
