{{-- Пункт текущего шага пути — вид В3 (05.12.2026, владелец выбрал из трёх макетов после «не чувствуется как нормальное
     приложение»: подпись, состояние и «кто, когда» тремя серыми строками, у каждого пункта свой левый край). Пункт — сама строка
     документа или человека: значок 36, название, второй строкой состояние цветом. Отдельной подписи над строками нет.
     - Строки есть (файл, человек, счёт) — они и говорят состояние своей второй строкой (`note` у `x-ui.file`, `x-route.manager-file`,
       `x-deal.contract-doc`, `x-deal.buyer`…); `label` — имя группы для экранного диктора.
     - Строк нет (`row` — пустая строка на месте того, чего ещё нет) — строка с пустой серой плиткой (`icon`): «Подписанный договор /
       ждём от менеджера»; ниже слот через 8 px (кнопка «Приложить за менеджера» во всю ширину). Без `state` — слово по `mark` («готово», «ждём»…).
     - `lead` — главная строка шага, чей ход (`x-route.who`): «Наш ход» 15, время сразу за ней 13 (`tone`: `late` и `need` — красным).
     `mark`: `ok`, `wait`, `check` (пришло, проверьте), `us`, `need` (нужно от нас — красным), `ice`. Значков-кружков у пунктов нет:
     состояние — цветом слова. Между пунктами воздух, линий и плашек нет. --}}
@props(['mark' => 'wait', 'label' => null, 'state' => null, 'tone' => null, 'lead' => false, 'row' => null, 'icon' => 'file'])
@php
    $tone ??= ['ok' => 'muted', 'check' => 'ok', 'need' => 'need', 'wait' => 'muted', 'us' => 'muted', 'ice' => 'muted'][$mark] ?? 'muted';
    $word = $state ?? (['ok' => 'готово', 'check' => 'пришло, проверьте', 'need' => 'нужно от нас', 'wait' => 'ждём', 'us' => 'наш ход', 'ice' => 'заморожен'][$mark] ?? null);
    $html = fn ($v) => $v instanceof \Illuminate\Contracts\Support\Htmlable ? $v->toHtml() : e($v);
    $row ??= ! $lead && $slot->isEmpty();
@endphp
<div {{ $attributes->class(['step-check', 'step-check--'.$mark, 'step-check--lead' => $lead]) }} @if (! $lead && ! $row && $label) role="group" aria-label="{{ $label }}" @endif>
    @if ($lead)
        @if ($label || $state)
            <div class="step-check-head">@if ($label)<span class="step-check-label">{{ $label }}</span>@endif @if ($state)<span class="step-check-state step-check-state--{{ $tone }}">{!! $html($state) !!}</span>@endif</div>
        @endif
    @elseif ($row)
        <div class="row step-row">
            <x-ui.row-icon :name="$icon" tile tone="muted"/>
            <span class="min-w-0 flex-1"><span class="block">{{ $label }}</span>@if ($word !== null)<span class="row-sub step-check-state--{{ $tone }}">{!! $html($word) !!}</span>@endif</span>
        </div>
    @endif
    @if ($slot->isNotEmpty())<div @class(['step-check-body', '!mt-0' => ! $lead || (! $label && ! $state)])>{{ $slot }}</div>@endif
</div>
