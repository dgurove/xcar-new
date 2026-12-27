{{-- Способ оплаты подбора — переключателем над самой оплатой, содержимое меняется с выбором (27.12.2026, владелец: «над оплатой отдельной
     строкой выбор способа оплаты»; кнопка «Вернуть ссылку» — «костыль»). Одна на CRM и деньги менеджера: способы —
     `IssueFeeContract::ways`, слоты `link`, `bill`, `cash` — что под каждым. Способ один — без переключателя. Выставлен счёт-договор —
     открыт «По счёту»; другой способ отменяет его сам, с вопросом у кнопки оплаты (`IssueFeeContract::toLink`). --}}
@props(['invoice', 'ways', 'link' => null, 'bill' => null, 'cash' => null])
@php
    $panes = array_intersect_key(['link' => $link, 'bill' => $bill, 'cash' => $cash], $ways);
    $mine = (int) old('invoice') === $invoice->id;
    $way = match (true) {
        (int) old('fee_contract') === $invoice->id, $mine && old('way') === 'transfer' => 'bill',
        $mine && old('way') === 'cash' => 'cash',
        default => $invoice->isFeeContract() ? 'bill' : 'link',
    };
    $way = isset($panes[$way]) ? $way : array_key_first($panes);
@endphp
<div data-controller="reveal" {{ $attributes->class('flex flex-col gap-3') }}>
    @if (count($ways) > 1)
        <x-ui.segment :name="'fee-way-'.$invoice->id" :value="$way" pick :options="$ways" aria-label="Способ оплаты"/>
    @endif
    @foreach ($panes as $key => $pane)
        <div class="flex flex-col gap-3" data-reveal-target="pane" data-reveal-key="{{ $key }}" @if ($key !== $way) hidden @endif>{{ $pane }}</div>
    @endforeach
</div>
