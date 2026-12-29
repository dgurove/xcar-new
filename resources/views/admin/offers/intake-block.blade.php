{{-- «Приём» в окошке открытого предложения (19.10.2026, владелец: «посмотри другие вкладки, может там тоже переделать
     действие»): срок приёма и что с ним сделать — кнопками, а не пунктами «Действий». Идёт — «+15 мин», «+1 ч». Закрыт
     без подтверждений (вкладка «Приём закрыт») — главное «Возобновить до …» одним нажатием (обычный срок от сейчас, не
     позже срока обязывающего — `Binding::clampClose`) и «+1 ч»; закрыт с подтверждениями — выбирают подтверждение ниже,
     продление серым. Другая дата и кому показывать — строкой «Показ» (шторка). Горит без подтверждений (3 часа до конца, ни
     одного) — ещё «Снизить цену» (шторка) и «Уведомить менеджеров» (`NoBidsAlarm::notify`), 22.10.2026.
     Без срока (06.12–21.12.2026 так продавалась Альфа на нашей стоянке; с 21.12 — 2 недели, `SaleTerm`) — «Приём без срока», продлевать нечего;
     дату ставят строкой «Показ». --}}
@php
    $closeAt = $offer->bids_close_at;
    $endless = $closeAt === null;
    $live = $endless || $closeAt->isFuture();
    $renewAt = \App\Offers\SaleTerm::closeAt($offer, now());
    // Модератору подтверждения не показаны (`$waiting` пуст), но они есть: не «без подтверждений» (`Selling`).
    $none = ! \App\Offers\Selling::confirmed($offer);
    $renew = ! $live && $none && ($renewAt === null || $renewAt->isFuture());
    // Горит без подтверждений (22.10.2026, владелец): до конца приёма 3 часа, а подтверждений нет — снизить цену или позвать
    // менеджеров тут же, рядом с продлением.
    $burning = ! $endless && $live && $none && $closeAt->lte(now()->addHours(\App\Offers\Actions\NoBidsAlarm::HOURS));
@endphp
<section class="box now-card flex w-full flex-col gap-3">
    {{-- Срок — нажатием на заголовок (06.12.2026, владелец: «как нормально срок поменять, я охуею до 7 дней по 1ч прокликивать»):
         шторка «Показ» строки «Цен» (`x-offer.showing-row`, событие `showing-{номер}:open`), «Конец приёма» — календарём. --}}
    <button type="button" class="flex flex-wrap items-baseline gap-x-2 text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="showing-{{ $n }}:open">
        {{-- Срочное (15.12.2026, «Сделать срочным…» из «⋯», `MakeUrgent`) — огонёк и слово «Срочно» цветом огня перед сроком. --}}
        <h2 class="flex items-center gap-1 text-base">@if ($offer->isUrgent())<x-ui.icon name="urgent" fill class="size-4 shrink-0 text-fire"/><span><span class="text-fire">Срочно</span>, приём до {{ \App\Support\Ago::day($closeAt, true) }}</span>@else{{ $endless ? 'Приём без срока' : ($live ? 'Приём до '.\App\Support\Ago::day($closeAt, true) : 'Приём закрыт') }}@endif<x-ui.icon name="edit" class="size-4 shrink-0 text-ink-dim"/></h2>
        @if ($endless)
        @elseif ($live)
            <span class="nums text-sm {{ $offer->isEndingSoon() ? 'text-urgent' : 'text-ink-muted' }}" data-controller="timer" data-timer-until-value="{{ $closeAt->toIso8601String() }}" data-timer-done-value="закрыт" data-timer-coarse-value="true">{{ \App\Support\Ago::left($closeAt, 'ещё') }}</span>
        @else
            <span class="nums text-sm text-ink-muted">{{ \App\Support\Ago::html($closeAt, true, words: false) }}</span>
        @endif
    </button>
    {{-- Эксклюзив оценившего (`FirstLook`, 02.11.2026): сначала только ему, потом всем. --}}
    @if ($offer->first_look_until)
        {{-- Эксклюзив кончился, а подтверждение живое — всем, только когда по нему откажут (07.11.2026). --}}
        <p class="text-sm text-ink-muted">{{ $offer->first_look_until->isPast()
            ? 'Только '.($offer->firstLookUser?->shortName() ?? 'оценившему').', всем после отказа по его подтверждению'
            : 'До конца приёма только '.($offer->firstLookUser?->shortName() ?? 'оценившему').', потом всем' }}</p>
    @endif
    {{-- Эксклюзив за оценку (`Exclusive`, 19.12.2026, Hongyan 908 2612145551: в «Приёме» его не было видно — только в «Кому
         показывать»): кому и до когда, потом всем. --}}
    @php $exclusive = $offer->first_look_until ? collect() : \App\Offers\Exclusive::running($offer); @endphp
    @if ($exclusive->isNotEmpty())
        <p class="text-sm text-ink-muted">Только {{ $exclusive->pluck('user')->filter()->map->shortName()->unique()->implode(', ') }} до {{ \App\Support\Ago::at($exclusive->max('exclusive_until'), true, words: false) }}, потом всем</p>
    @endif
    {{-- После отказа менеджера (19.11.2026, `LapseRefused`): никто не подтвердит до конца приёма — снимется и поставщику «не
         актуально»; «Не снимать» — авто-снятие гаснет. --}}
    @if ($offer->lapse_since)
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <p class="min-w-0 flex-1 text-sm text-ink-muted">Если никто не подтвердит до конца приёма, ТС снимется с продажи, а поставщику уйдёт «не актуально»</p>
            @if ($admin)<form method="post" action="/offers/{{ $n }}/keep-on-sale" class="contents">@csrf<button class="btn btn-s btn-quiet shrink-0">Не снимать</button></form>@endif
        </div>
    @endif
    {{-- «Показ» — строкой в блоке «Цены» (`x-offer.showing-line`, 23.11.2026), не здесь. --}}
    @unless ($endless)
    <div class="flex flex-wrap gap-2">
        @if ($renew)
            <form method="post" action="/offers/{{ $n }}/extend" class="flex min-w-0 flex-1">@csrf<input type="hidden" name="renew" value="1">
                <button class="btn btn-s btn-accent min-w-0 flex-1">{{ $renewAt ? 'Возобновить до '.\App\Offers\Slots::phrase($renewAt) : 'Возобновить без срока' }}</button>
            </form>
        @endif
        @if ($burning)
            <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="lower-{{ $n }}:open">Снизить цену</button>
            @if ($admin)
            <form method="post" action="/offers/{{ $n }}/no-bids" class="flex" data-turbo-confirm="Уведомить менеджеров?" data-turbo-confirm-text="«Ни одного подтверждения» уйдёт всем, кому машина открыта" data-turbo-confirm-label="Уведомить">@csrf
                <button class="btn btn-s btn-quiet">Уведомить менеджеров</button>
            </form>
            @endif
        @endif
        @foreach ($renew ? [60 => '+1 ч'] : [15 => '+15 мин', 60 => '+1 ч'] as $minutes => $label)
            <form method="post" action="/offers/{{ $n }}/extend" class="flex">@csrf<input type="hidden" name="minutes" value="{{ $minutes }}">
                <button class="btn btn-s btn-quiet nums">{{ $label }}</button>
            </form>
        @endforeach
    </div>
    @endunless
    @if ($burning)
        <div class="contents" data-controller="sheet" data-action="lower-{{ $n }}:open@window->sheet#open">
            <x-ui.sheet :id="'lower-'.$n" title="Снизить цену">
                <form method="post" action="/offers/{{ $n }}/lower-price" class="flex flex-col gap-4" data-price-guard="edit" data-price-guard-offer="{{ $n }}">@csrf @if ($errors->has('price_check'))<input type="hidden" name="price_ok" value="1">@endif
                    <div class="fields">
                        <x-ui.field name="asking_price" :id="'lower-price-'.$n" label="Цена продажи, ₽" :value="\App\Support\Money::nums($offer->asking_price)" required/>
                    </div>
                    <x-ui.sheet-foot>Снизить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    @endif
</section>
