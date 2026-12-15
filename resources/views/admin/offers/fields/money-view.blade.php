{{-- «Цены» текстом (06.10.2026, «Изменить / Готово»): плотными строками «подпись слева, сумма справа», как настройки
     iOS; правый край сумм — по «Изменить». Порядок — как у полей: оценочная, закупочная, заявленная, цена продажи,
     минимальная (заявленная и минимальная — как посчитаны); пустые не показываются. Гаражной — только закупочная.
     Цену правили (14.10.2026, `Offers\PriceHistory`) — прежняя сумма зачёркнутой, нажатие — шторка со всеми правками:
     когда, кто, откуда; у закупочной там же закупочная в сделке. Срок обязывающего — в «Показе» (19.10.2026). --}}
@php
    use App\Support\Money;
    $garageOnly ??= false;
    $history = \App\Offers\PriceHistory::of($offer);
    $rows = array_filter($garageOnly ? ['floor_price' => ['Закупочная', $offer->floor_price]] : [
        'value' => ['Оценочная', $offer->value],
        'floor_price' => ['Закупочная', $offer->floor_price],
        'publish_price' => ['Заявленная', $offer->declaredPrice()],
        'asking_price' => ['Цена продажи', $offer->asking_price],
        'min_bid_price' => ['Минимальная', $offer->minBid()],
    ], fn ($row) => (bool) $row[1]);
@endphp
<dl class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2 leading-snug">
    @foreach ($rows as $field => [$label, $value])
        <dt class="text-ink-muted">{{ $label }}</dt>
        <dd @class(['nums text-right', 'font-semibold' => $field === 'asking_price', 'text-danger' => $field === 'asking_price' && ($offer->marginMark()['tone'] ?? null) === 'loss'])>
            @if ($history->has($field))
                <span class="contents" data-controller="sheet">
                    <button type="button" class="nums text-right tap-target-after" data-action="sheet#open">@if (($was = $history->previous($field)) && $was !== (int) $value)<s class="mr-1.5 text-sm font-normal text-ink-muted">{{ Money::nums($was) }}</s>@endif{{ Money::rub($value) }}</button>
                    <x-ui.sheet :id="'price-'.$field.'-'.$offer->number" :title="$label">
                        {{-- Строка изменения (01.12.2026, обход окон): сумма и дата «30.11 14:33» справа одной строкой (дата в xcar — dd.mm
                             через `Ago`, всегда справа), ниже кто и почему — словами, а не «30 ноя» под суммой. --}}
                        <div class="flex flex-col gap-3 text-left font-normal text-ink">
                            @foreach ($history->rows($field) as $row)
                                <div>
                                    <div class="flex items-baseline gap-3">
                                        <span class="nums min-w-0 flex-1 leading-snug">{{ \App\Support\Changes::pair('floor_price', $row['was'], $row['now']) }}@if (! empty($row['deal'])) <span class="text-ink-muted">в сделке</span>@endif</span>
                                        <span class="shrink-0 text-sm text-ink-muted">{!! \App\Support\Ago::html($row['at'], true, words: false) !!}</span>
                                    </div>
                                    @if ($row['user'] || $row['why'])
                                        <div class="mt-0.5 text-sm text-ink-muted">{{ implode(', ', array_filter([$row['user']?->shortName(), $row['why']])) }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </x-ui.sheet>
                </span>
            @else
                {{ Money::rub($value) }}
            @endif
        </dd>
    @endforeach
</dl>
<x-offer.b2b-term :offer="$offer" class="mt-2"/>
