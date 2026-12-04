{{-- Оплата счёта строкой `x-money.line`: способ иконкой, что и когда, у ссылки — чем заплатили; сотруднику ещё комиссия
     и зачислено ли на счёт. Заявка менеджера — оранжевым «ждёт подтверждения», отклонённая — зачёркнутой с причиной.
     slip — адрес платёжки: строкой файла под строкой, открывается шторкой документов. title и icon — у выплаты свои.
     Слот `acts` уходит строке как есть; `prefix` — своё имя шторкам, когда та же заявка ещё раз на странице (`x-deal.money-lock`). --}}
@props(['payment', 'attempt' => null, 'staff' => false, 'slip' => null, 'title' => null, 'icon' => null, 'prefix' => ''])
@php
    use App\Billing\PaymentSource; use App\Billing\PaymentState; use App\Billing\Acquiring\PayMethod;
    $p = $payment; $a = $attempt; $day = \App\Support\Ago::day($p->paid_at);
    $file = $slip ? $p->slip() : null;
    [$ico, $head, $sub, $tone] = match (true) {
        $p->state === PaymentState::Rejected => [$p->source->icon(), 'Не поступила', $p->reject_reason ?: $day, 'danger'],
        $p->state === PaymentState::Claimed => [$p->source->icon(), $p->source === PaymentSource::Cash ? 'Наличные' : 'Оплата по счёту', ($p->source === PaymentSource::Cash ? 'отдали ' : 'сообщили ').$day.', '.($p->staffWait() === 'нет документа об оплате' || $staff ? ($p->staffWait() ?? 'ждёт подтверждения') : 'ждёт подтверждения'), 'urgent'],
        // Коротко — строка не разваливается на три (16.11.2026, владелец: «убогая вёрстка»): что засчитана — второй строкой.
        // Зачёт — подписью того, как пришли деньги исходного счёта (18.11.2026, владелец: «по ссылке за машину НИКОГДА не платят»:
        // банковский перевод, засчитанный в сделку, стоял «Оплатой по ссылке»): перевод — «Оплата по счёту», наличные — «Наличные».
        $p->source === PaymentSource::Credit => (function () use ($p, $day) {
            $origin = $p->credit_invoice_id ? \App\Billing\Payment::where('invoice_id', $p->credit_invoice_id)->where('source', '!=', PaymentSource::Credit->value)->latest('id')->value('source') : null;
            $origin = $origin instanceof PaymentSource ? $origin : PaymentSource::tryFrom((string) $origin);
            return match ($origin) {
                PaymentSource::Acquiring => ['offset', 'Оплата по ссылке', $day.', засчитана', 'open'],
                PaymentSource::Cash => ['cash', 'Наличные', $day.', засчитаны', 'open'],
                default => ['bank', 'Оплата по счёту', $day.', засчитана', 'open'],
            };
        })(),
        // Вознаграждение, вычтенное в старых счетах зачётом (до 18.11.2026: теперь счёт сразу за вычетом его).
        $p->source === PaymentSource::Offset => ['offset', 'Вознаграждение', $day, 'muted'],
        $p->source === PaymentSource::Acquiring => [PayMethod::icon($a?->method), 'Оплата по ссылке', $day.' '.PayMethod::label($a?->method)
            .($staff && $a?->fee() > 0 ? ', комиссия '.\App\Support\Money::exact($a->fee()) : '')
            .($staff && $a ? ($a->payout ? ', на счёте с '.\App\Support\Ago::day($a->payout->booked_at) : ', ждёт зачисления') : ''), 'open'],
        $p->source === PaymentSource::Cash => ['cash', 'Наличные', $day, 'open'],
        default => ['bank', 'Оплата по счёту', $day.($p->refNumber() ? ', п/п '.$p->refNumber() : ''), 'open'],
    };
@endphp
<x-money.line :icon="$icon ?? $ico" :title="$title ?? $head" :sub="$sub" :amount="$p->amount" :tone="$tone" :strike="$p->state === PaymentState::Rejected" {{ $attributes }}>
    @if ($file || (isset($acts) && $acts->isNotEmpty()))
        <x-slot:acts>
            @if ($file)
                {{-- Платёжка — строкой файла, как все документы (16.11.2026, владелец: чип «платёжка» — «это файл»). --}}
                @if ($staff)
                    {{-- Сотруднику — с «⋯ Убрать», пока заявку не проверили (04.12.2026, `x-deal.slip-row`). --}}
                    <x-deal.slip-row :payment="$p" :href="$slip" :prefix="$prefix" class="w-full"/>
                @else
                    <x-ui.file name="Документ об оплате" :mime="$file->mime_type" :bytes="$file->size" :size="\App\Support\Ago::at($file->created_at, true, words: false)" :href="$slip" class="w-full"/>
                @endif
            @endif
            {{ $acts ?? '' }}
        </x-slot:acts>
    @endif
</x-money.line>
