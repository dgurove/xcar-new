{{-- «Осмотр» — поля продажи, а не машины (19.10.2026: «Транспортное средство» теперь один блок с парковкой): город факт и
     город продажи (`x-offer.sale-city`, 14.11.2026), адрес
     осмотра с глазиком «на сайте», описание. Та же карточка блока машины (`x-car.card`): с публикации — «Изменить / Готово»,
     в окошке строки — разделом. Ошибка формы «Получения» (адрес — общее поле) блок не раскрывает. --}}
@php
    $as ??= 'card';
    $fold ??= null;
    $keys = ['settlement_id', 'sale_settlement_id', 'inspection_address', 'description'];
    if ($fold && ! str_starts_with((string) old('_form'), 'handover-') && $errors->hasAny($keys)) {
        $fold = false;
    }
    $description = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</div>', '</p>'], "\n", (string) $offer->description))));
    $grid = $as === 'card' ? 'grid grid-cols-2 gap-3 @4xl:grid-cols-3' : 'grid grid-cols-[repeat(2,minmax(0,1fr))] gap-x-2 gap-y-2.5';
    // Спор о городе (`Cars\Sources\Variants`) — меткой у поля «Город».
    $city = \App\Cars\Sources\Variants::visible($offer, ['city'])['city'] ?? null;
    // Города из источников — первыми в списке поля (и выбранные раньше, и отклонённые: `Values::known`).
    $cityNow = $offer->settlement_id;
    $cityPinned = \App\Cars\Sources\Variants::can($offer) ? collect(\App\Cars\Sources\Values::known($offer->car_id)['city'] ?? [])
        ->reject(fn ($i) => (int) ($i['write']['settlement_id'] ?? 0) === (int) $cityNow)
        ->map(fn ($i) => ['id' => $i['write']['settlement_id'], 'label' => $i['label'], 'hint' => $i['from']])->values()->all() : [];
    $empty = ! $offer->settlement_id && ! $city && ! filled($offer->inspection_address) && $description === '';
@endphp
<x-car.card title="Осмотр" :fold="$fold" :empty="$empty" :as="$as">
    <x-slot:top>
        <x-car.variants :lane="$offer" :variants="array_filter(['city' => $city])"/>
    </x-slot:top>
    <x-slot:view>
        @unless ($empty)
            <div class="{{ $grid }} !gap-y-2.5 leading-snug">
                @if ($offer->settlement || $city)
                    <div class="min-w-0">
                        <div class="field-label">Город факт</div>
                        @if ($offer->settlement)<div class="mt-0.5 break-words"><x-ui.place>{{ $offer->settlement->title() }}</x-ui.place></div>@endif
                        <x-car.variant-hint :v="$city" :car="$offer->car_id"/>
                    </div>
                @endif
                @if ($offer->sellsElsewhere())
                    <div class="min-w-0">
                        <div class="field-label">Город продажи</div>
                        <div class="mt-0.5 break-words"><x-ui.place>{{ $offer->saleSettlement?->title() }}</x-ui.place></div>
                    </div>
                @endif
                @if (filled($offer->inspection_address))<div class="col-span-2 min-w-0"><div class="field-label">Адрес осмотра</div><div class="mt-0.5 break-words">{{ $offer->inspection_address }}</div></div>@endif
                @if ($description !== '')<div class="col-span-full min-w-0"><div class="field-label">Описание</div><p class="mt-0.5 line-clamp-2 whitespace-pre-line text-ink-muted">{{ $description }}</p></div>@endif
            </div>
        @endunless
    </x-slot:view>
    <div class="{{ $grid }}">
        {{-- Города нет, и поле «Город» уже стоит у «Цен» этой формы (окно, `SaleCity::claimFact`) — второго с тем же именем нет. --}}
        @if ($offer->settlement_id || \App\Offers\SaleCity::claimFact($offer, $form ?? 'offer-form'))
        <x-ui.combobox name="settlement_id" label="Город факт" url="/reference/settlements" create="/reference/settlements" :value="$offer->settlement_id" :text="$offer->settlement?->title()" :pinned="$cityPinned">
            <x-slot:hint><x-car.variant-hint :v="$city" :car="$offer->car_id"/></x-slot:hint>
        </x-ui.combobox>
        @endif
        {{-- Форма — окна (`$form`) или редактора (`offer-form`): в ней поле одно, у кого раньше (`SaleCity::claim`). --}}
        <x-offer.sale-city :offer="$offer" :form="$form ?? 'offer-form'" class="col-span-2 min-w-0 self-end"/>
        <x-ui.field name="inspection_address" label="Адрес осмотра" :value="$offer->inspection_address" span="col-span-2">
            <x-slot:after><x-ui.eye-check name="show_address" :checked="$offer->show_address" label="Показывать адрес на сайте"/></x-slot:after>
        </x-ui.field>
        <x-ui.field name="description" label="Описание" type="textarea" :value="$offer->description" span="col-span-full"/>
    </div>
</x-car.card>
