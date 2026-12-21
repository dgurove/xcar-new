{{-- Кто забирает ТС, когда её отдают (`Give`, `AssignDealPickup`) — один кусок на сделку и гараж. Сделка: «Забирает
     автомобиль» — менеджер (исполнитель вывоза) или «Логистика» (как назначит админ); вывоз уже поручен другому — по
     умолчанию «Логистика», то есть как назначено. 19.10.2026, владелец («не должно быть автоматически, что менеджер
     забирает» — Lada Granta ушла Екатерине и пропала из логистики, а её хотели отдать Татьяне): у сделки по умолчанию
     всегда «Логистика», менеджер — только если вывоз уже поручен ему. У гаража «Везёт в гараж» по-прежнему менеджер. Гараж: ещё «Где ТС» (04.10.2026: бывает, менеджер её уже вывез — тогда
     подготовка сразу) и «Везёт в гараж»; вывоз у гаражной есть всегда. Забрали уже или ТС на нашей парковке — ничего.
     21.10.2026, владелец: «знаю, к кому повезут и откуда, а кто повезёт — ещё нет» — первым «Не определено» (`later`),
     у сделки оно и по умолчанию; у гаража по умолчанию по-прежнему менеджер. «Когда» (21.10.2026, владелец: «не хватает
     даты на случай, если уже вывезли») — при «Уже у …» в гараж и «Уже забрал» в сделку: вывоз закрывается этой датой. --}}
@props(['offer', 'garage' => false, 'manager' => null])
@php
    $t = \App\Logistics\Transport::openFor($offer);
    $already = $manager && $t?->executor_id === $manager->id;
    $byManager = $garage ? (! $t?->executor_id || $already) : $already;
    $pick = old('pickup', $byManager ? 'manager' : ($garage ? 'us' : 'later'));
    // ТС стоит на нашей парковке (13.11.2026, владелец: «не хватает варианта „у нас на стоянке“, нам же это известно») — у гаража
    // «Где ТС» третьим вариантом с её названием, отмечен сам; «Везёт в гараж» тогда нет — со стоянки её выдают заявкой парковки.
    $stored = $offer->onPark();
    $coming = $offer->parkVehicle?->state === \App\Park\VehicleState::Expected;
    $shows = $garage ? ! $offer->pickedUp() || $stored : $offer->pickupChoosable();
    $where = old('where', $stored ? 'park' : 'owner');
@endphp
@php
    $when = old('arrived_at', now()->format('Y-m-d\TH:i'));
@endphp
@if ($shows)
    <div class="pickup-choice contents">
    @if ($garage)
        {{-- Гараж «Себе» (`.give-garage` с «Кому» = «Себе», 19.10.2026): «Уже у нас», а «Везёт в гараж» нет — только логистика. --}}
        <div class="flex flex-col gap-1.5">
            <span class="field-label">Где ТС</span>
            <div class="flex flex-wrap gap-2">
                <label class="choice"><input type="radio" name="where" value="owner" @checked($where === 'owner')><span>У страховой</span></label>
                @if ($stored)<label class="choice"><input type="radio" name="where" value="park" @checked($where === 'park')><span class="inline-flex items-center gap-1.5"><x-park.mark/>{{ $coming ? 'Едет к нам на стоянку' : ($offer->parkVehicle->yard?->label() ?? 'На нашей стоянке') }}</span></label>@endif
                <label class="choice"><input type="radio" name="where" value="arrived" @checked($where === 'arrived')><span><span class="give-to-manager">{{ $manager?->holdsAsBuyer() ? 'Уже у покупателя' : 'Уже у менеджера' }}</span><span class="give-to-buyer">Уже у покупателя</span><span class="give-to-self">Уже у нас</span></span></label>
            </div>
        </div>
        <div class="give-carry">
            <div class="flex flex-col gap-1.5">
                <span class="field-label">Везёт в гараж</span>
                <div class="flex flex-wrap gap-2">
                    <label class="choice"><input type="radio" name="pickup" value="later" @checked($pick === 'later')><span>Не определено</span></label>
                    <label class="choice"><input type="radio" name="pickup" value="manager" @checked($pick === 'manager')><span>@if ($manager){{ $manager->shortName() }} сам@else<span class="give-to-manager">Менеджер сам</span><span class="give-to-buyer">Покупатель сам</span>@endif</span></label>
                    <label class="choice"><input type="radio" name="pickup" value="us" @checked($pick === 'us')><span>Логистика</span></label>
                </div>
            </div>
        </div>
    @else
    <div class="flex flex-col gap-1.5">
        <span class="field-label">Забирает автомобиль</span>
        <div class="flex flex-wrap gap-2">
            <label class="choice"><input type="radio" name="pickup" value="later" @checked($pick === 'later')><span>Не определено</span></label>
            <label class="choice"><input type="radio" name="pickup" value="manager" @checked($pick === 'manager')><span>{{ $manager?->shortName() ?? 'Менеджер' }}</span></label>
            <label class="choice"><input type="radio" name="pickup" value="us" @checked($pick === 'us')><span>Логистика</span></label>
            <label class="choice"><input type="radio" name="pickup" value="taken" @checked($pick === 'taken')><span>Уже забрал</span></label>
        </div>
    </div>
    @endif
    <div class="give-when fields">
        <x-ui.field name="arrived_at" :id="'arrived-at-'.$offer->id.($garage ? '-g' : '-d')" label="Когда" type="datetime-local" :value="$when" :max="now()->format('Y-m-d\TH:i')"/>
    </div>
    </div>
@elseif ($garage)
    <input type="hidden" name="where" value="arrived">
@endif
