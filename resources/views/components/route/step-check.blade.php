{{-- Секция текущего шага пути (01.12.2026, владелец выбрал макет «шаг одним языком»: «надо нормальный красивый дизайн всего
     наполнения шага, в том числе „Ждём менеджера“ и „Что показываем“ — всё должно органично красиво выглядеть»). Всё внутри шага —
     этой одной деталью: чей ход (`x-route.who`), письмо поставщика, документы, покупатель, собственник, оплата.
     Подзаголовок 13 серым, сразу за ним маленький значок (`mark`: `ok` — готово, лаймовая галка; `wait` — ждём, пустой круг; `check` —
     пришло, проверьте, лаймовое кольцо с «?»; `us` — наш ход, лаймовое кольцо с точкой; `need` — нужно от нас, красный «!»;
     `ice` — заморожен, снежинка), справа на той же строке `state` — время, дата или состояние словом (`tone`: `late` и `need` —
     красным, `ok` — лаймом). Ниже строки 15: файлы, люди, контрагенты, «Приложить за менеджера» серой кнопкой со скрепкой (`.claim-acts`), второстепенное словами (`.step-check-link--plain`). Между
     секциями воздух (`.step-checks`), линий и плашек нет. Без `label` — подпись даёт сама строка (собственник).
     `lead` — главная строка шага, чей ход (`x-route.who`): 15 цветом текста, время сразу за ней мелко, без нейтрального значка (01.12.2026,
     вариант 2 владельца: «всё мелкое серое одного веса — главного не видно»). --}}
@props(['mark' => 'wait', 'label' => null, 'state' => null, 'tone' => null, 'lead' => false])
@php
    $tone ??= ['ok' => 'muted', 'check' => 'muted', 'need' => 'need', 'wait' => 'muted', 'us' => 'muted', 'ice' => 'muted'][$mark] ?? 'muted';
@endphp
<div {{ $attributes->class(['step-check', 'step-check--'.$mark, 'step-check--lead' => $lead]) }}>
    @if ($label || $state)
        <div class="step-check-head">
            @if ($label)<span class="step-check-label">{{ $label }}</span>@endif
            @if ($mark)
                <span class="step-check-mark" aria-hidden="true">@if ($mark === 'ok')<x-ui.icon name="check" class="size-2.5"/>@elseif ($mark === 'check')?@elseif ($mark === 'need')!@elseif ($mark === 'ice')<x-ice.flake class="size-3.5"/>@endif</span>
            @endif
            @if ($state)<span class="step-check-state step-check-state--{{ $tone }}">{!! $state instanceof \Illuminate\Contracts\Support\Htmlable ? $state->toHtml() : e($state) !!}</span>@endif
        </div>
    @endif
    @if ($slot->isNotEmpty())<div @class(['step-check-body', '!mt-0' => ! $label && ! $state])>{{ $slot }}</div>@endif
</div>
