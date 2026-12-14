{{-- Получение автомобиля (`Offers\Handover`) внутри задачи сделки: «От XCAR» и карточка `x-ui.info` — место с адресом под ним
     (нажатие — карта), когда, контакт с телефоном ссылкой. Что делать — заголовок задачи
     («Заберите автомобиль»), здесь только сведения. «Автомобиль забрал» вывоза без шага продажи (Альфа) ставит сам шаг. --}}
@php
    /** @var \App\Offers\Handover $handover */
    $map = $handover->address ? 'https://yandex.ru/maps/?text='.rawurlencode($handover->address) : null;
@endphp
<section @class(['handover', 'mt-4' => $caption ?? true]) aria-label="Получение автомобиля">
    {{-- Не «От поставщика» (03.11.2026, владелец: менеджеру не говорим даже, что пришёл ответ страховой): сведения дал XCAR —
         поля шага, вывоз, парковка, показанное админом (`Disclosure`). Значками, без колонки подписей (11.11.2026). --}}
    @if ($caption ?? true)<p class="handover-cap">От XCAR</p>@endif
    <x-ui.info>
        @if ($handover->where || $handover->address)
            <x-ui.info-row icon="place" :href="$map" :sub="$handover->where ? $handover->address : null">{{ $handover->where ?: $handover->address }}</x-ui.info-row>
        @endif
        <x-ui.info-row icon="wait" class="nums">{{ $handover->dateLabel() }}</x-ui.info-row>
        {{-- Кто везёт — строкой той же карточки (`car-card`). --}}
        @if ($carrier ?? null)<x-ui.info-row icon="cat-truck">{{ $carrier }}</x-ui.info-row>@endif
        {{-- Несколько контактов владельца (17.11.2026) — строкой на каждого: имя, под ним телефон. --}}
        @if ($handover->contacts)
            @foreach ($handover->contacts as $c)
                <div class="info-row">
                    <x-ui.icon name="person" class="info-icon size-5"/>
                    <span class="min-w-0 flex-1">
                        @if ($c['name'])<span class="block break-words">{{ $c['name'] }}</span>@endif
                        @if ($c['phone'])<x-ui.tel :value="$c['phone']" class="block w-fit"/>@endif
                    </span>
                </div>
            @endforeach
        @elseif ($handover->name || $handover->phone)
            <div class="info-row">
                <x-ui.icon name="person" class="info-icon size-5"/>
                <span class="min-w-0 flex-1">
                    @if ($handover->name)<span class="block break-words">{{ $handover->name }}</span>@endif
                    @if ($handover->phone)<x-ui.tel :value="$handover->phone" class="block w-fit"/>@endif
                    @if ($handover->phone2)<x-ui.tel :value="$handover->phone2" class="block w-fit"/>@endif
                </span>
            </div>
        @elseif ($handover->buyerPicks)
            {{-- Контакт ещё не показали (15.11.2026, владелец: у менеджера было только «заберите у владельца» — он не знал, что
                 контакт будет): ждать, а не искать. --}}
            <x-ui.info-row icon="person"><span class="text-ink-muted">Контакт владельца пришлём</span></x-ui.info-row>
        @endif
    </x-ui.info>
</section>
