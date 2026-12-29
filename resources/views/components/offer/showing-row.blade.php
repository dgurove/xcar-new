{{-- «Показ» строкой (19.10.2026, владелец: «компактно над кнопками с возможностью поменять, по нажатию окошко, где всё, что
     с показом связано»): в блоке «Цены» черновика и в плашке «Приём» открытого — в окошке строки и в редакторе. Сверху срок
     приёма («Приём до 22 окт, 17:00»; не вписан — как его посчитает публикация, `Slots::closeFor`; в «Приёме» его нет — `when=false`, срок в заголовке плашки), ниже кому показывать
     (`AudienceRules::summary`) и отметки показа, что не по умолчанию. Нажатие — шторка «Показ» с полями модуля
     (`x-offer.showing as=sheet`), «Сохранить» отправляет форму `form`, сводку перерисовывает её ответ. Кто продаёт (`Offers\Selling`). --}}
@props(['offer', 'form', 'summary' => null, 'when' => true])
@php
    use App\Offers\{AudienceRules, Slots};
    $close = $offer->bids_close_at;
    $when = $when === false ? false : ($close && $close->isFuture()
        ? 'Приём до '.\App\Support\Ago::day($close, true)
        : 'Приём '.config('xcar.bids_window_days').' '.\App\Support\Plural::of((int) config('xcar.bids_window_days'), ['день', 'дня', 'дней']).' с выхода, до '.sprintf('%02d:00', (int) config('xcar.bids_close_hour')));
    $marks = array_filter([
        $offer->recommended ? 'рекомендуем' : null,
        $offer->share_locked ? 'без шеринга' : null,
        ! $offer->chat_enabled ? 'без чата' : null,
        ! $offer->garage_allowed ? 'без гаража' : null,
    ]);
    // Эксклюзив за оценку (`Exclusive`, 09.11.2026) встанет сам при выходе — сводка сразу такая, какой будет.
    $owed = in_array($offer->state, [\App\Offers\OfferState::Draft, \App\Offers\OfferState::Gallery], true) ? \App\Offers\Exclusive::due($offer) : collect();
    $rules = $owed->isNotEmpty() ? \App\Offers\Exclusive::rules(AudienceRules::of($offer), $owed, $offer) : AudienceRules::of($offer);
    $who = AudienceRules::summary($rules).($marks ? ', '.implode(', ', $marks) : '');
    // Оценивали, эксклюзив не решён — вместо сводки «кому» оранжевым (24.11.2026, владелец: макет Б1); решают в шторке.
    $undecided = in_array($offer->state, [\App\Offers\OfferState::Draft, \App\Offers\OfferState::Gallery], true)
        && ! $offer->isScheduled() && \App\Offers\Exclusive::undecided($offer)->isNotEmpty();
    // Срок обязывающего — чипом в шапке окна и страницы (`x-offer.binding aside`, 12.11.2026), здесь второй раз нет; поле — в шторке.
    $id = 'showing-'.$offer->number.'-'.$form;
@endphp
@if (\App\Offers\Selling::opens(auth()->user(), $offer))
{{-- Нажатие на «Приём до …» плашки «Приём» (`intake-block`, 06.12.2026, владелец: «как нормально срок поменять») — та же шторка
     событием `showing-{номер}:open`. --}}
<div class="contents" data-controller="sheet" data-action="showing-{{ $offer->number }}:open@window->sheet#open">
    <button type="button" {{ $attributes->class(['showing-row']) }} data-action="sheet#open">
        <x-ui.icon name="people" class="size-5 shrink-0 text-ink-muted"/>
        <span class="min-w-0 flex-1">
            @if ($when !== false)<span class="block nums">{{ $when }}</span>@endif
            @if ($undecided)
                <span @class(['block text-urgent', 'text-sm' => $when !== false])>Эксклюзив за оценку не решён</span>
            @else
                <span @class(['block', 'text-sm text-ink-muted' => $when !== false])>{{ $who }}</span>
            @endif
        </span>
        <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
    </button>
    <x-ui.sheet :id="$id" title="Показ">
        <x-offer.showing :offer="$offer" :form="$form" :summary="$summary" as="sheet"/>
        {{-- `data-save-part` — на странице уходят только поля показа, если тронуты только они (`save_bar_controller`). --}}
        <x-ui.sheet-foot type="submit" foot="mt-4" :form="$form" data-action="sheet#close" data-save-part="exclusive_off binding_until bids_close_at audience_rules recommended chat_enabled share_locked garage_allowed">Сохранить</x-ui.sheet-foot>
    </x-ui.sheet>
</div>
@endif
