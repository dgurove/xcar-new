{{-- Пункт «что нужно на шаге» текущего шага пути (01.12.2026, владелец выбрал вариант В: «документы шага списком с отметками»; до того
     в шаге подряд шли договор, собственник, «Ждём менеджера», файлы, заморозка — «лютейшее месиво, без структуры»). Отметка слева:
     `ok` — готово (лаймовая галка), `wait` — ждём (пустой круг), `check` — пришло, проверьте (лаймовый круг с «?»), `need` — нужно от
     нас (красный круг с «!»). Над телом — название пункта и справа его состояние словом, тело — файлы и строки (`x-ui.file`,
     строки «Продажи» подписью над значением, кнопки); без `label` — подпись даёт сама строка (покупатель, собственник). Обёртка списка — `.step-checks`. --}}
@props(['mark' => 'wait', 'label' => null, 'state' => null])
@php
    $tone = ['ok' => 'text-open', 'check' => 'text-open', 'need' => 'text-danger', 'wait' => 'text-ink-muted'][$mark] ?? 'text-ink-muted';
@endphp
<div {{ $attributes->class(['step-check', 'step-check--'.$mark]) }}>
    <span class="step-check-mark" aria-hidden="true">@if ($mark === 'ok')<x-ui.icon name="check" class="size-3"/>@elseif ($mark === 'check')?@elseif ($mark === 'need')!@endif</span>
    <div class="step-check-main">
        @if ($label || $state)<div class="step-check-head"><span>{{ $label }}</span>@if ($state)<span class="{{ $tone }} text-right">{{ $state }}</span>@endif</div>@endif
        @if ($slot->isNotEmpty())<div @class(['step-check-body', '!mt-0' => ! $label && ! $state])>{{ $slot }}</div>@endif
    </div>
</div>
