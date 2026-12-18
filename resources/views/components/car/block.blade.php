{{-- Блок машины (`Cars\CarFields::BLOCKS`) — один на CRM и парковку (19.10.2026, владелец: «один и тот же модуль кода и
     стиля, потому что это одно»): те же подписи, сетка, вид текстом и поля. Машина — `carRecord()` дорожки, вендор —
     своей стороны (у продажи — продажи, у парковки — парковки); имя поля — имя дорожки (`CarFields::name`). Новая
     машина (заявка руками, разбор письма) — значения из `$values`. Что у продажи своего — суффиксы номера убытка
     (Мигторг, «б/н»), глазик VIN, «С НДС» по вендору. --}}
@props(['lane' => null, 'of' => null, 'block', 'values' => [], 'fold' => null, 'hints' => [], 'required' => [], 'as' => 'card', 'top' => null, 'without' => [], 'variantSheets' => true])
@php
    use App\Cars\CarFields;
    use App\Offers\{Offer, OfferState};
    use App\Support\Liters;
    $of ??= $lane ? $lane::class : null;
    $sale = $of === Offer::class;
    [$title, $columns] = CarFields::BLOCKS[$block];
    $car = $lane?->carRecord();
    $name = fn (string $c) => CarFields::name($of, $c);
    $raw = fn (string $c) => match (true) {
        $c === 'vendor_id' => $lane ? $lane->vendor_id : ($values['vendor_id'] ?? null),
        (bool) $car => $car->{$c},
        default => $values[$name($c)] ?? $values[$c] ?? null,
    };
    $vendor = $lane?->vendor ?? (($id = $values['vendor_id'] ?? null) ? \App\Vendors\Vendor::find($id) : null);
    $brand = $car?->brand ?? ($values['brand'] ?? null);
    $model = $car?->model ?? ($values['model'] ?? null);
    // Свёрнутый блок раскрывается сам, если в нём ошибка или расхождение (Мигторг, документы).
    $names = CarFields::names($of, $block);
    if ($fold && ($errors->hasAny($names) || array_intersect($hints, $names))) {
        $fold = false;
    }
    $text = function (string $c) use ($raw, $vendor, $brand, $model) {
        $v = $raw($c);
        return match (CarFields::kind($c)) {
            'vendor' => $vendor?->name,
            'brand' => $brand?->name,
            'model' => $model?->name,
            default => CarFields::show($c, $v),
        };
    };
    // Спорные поля блока (`Cars\Sources\Variants`) — меткой в самом поле, «или Белый ›» под значением и под полем ввода;
    // марка с моделью — у модели. Пустое спорное — ячейкой и в виде текстом.
    $variantFields = ['car' => ['car', 'vin', 'year', 'color', 'mileage'], 'papers' => ['plate', 'pts', 'sts'],
        'specs' => ['body', 'transmission', 'drive', 'fuel', 'engine_volume', 'engine_power']][$block] ?? [];
    $variants = $variantFields ? \App\Cars\Sources\Variants::visible($lane, $variantFields) : [];
    $hintOf = fn (string $c) => $variants[$c === 'model_id' ? 'car' : $c] ?? null;
    // Значения источников в полях правки — и выбранные раньше, и отклонённые (`Values::known`, 08.11.2026): ошибся
    // выбором — другой вариант под рукой. Что уже в поле — не предлагается.
    $known = $lane && $car && \App\Cars\Sources\Variants::can($lane) ? \App\Cars\Sources\Values::known($car->id) : [];
    $others = function (string $c) use ($known, $lane) {
        $f = $c === 'model_id' ? 'car' : $c;
        if (empty($known[$f])) {
            return [];
        }
        $now = \App\Cars\Sources\Values::current($lane, $f)['key'] ?? null;

        return array_values(array_filter($known[$f], fn ($i) => $now === null || ! \App\Cars\Sources\Values::same($f, (string) $i['key'], $now)));
    };
    // Выпадающий список поля: что сейчас (с галкой) и остальные значения источников; одно и то же — списка нет.
    $sourcesOf = function (string $c) use ($known, $lane, $others) {
        $rest = $others($c);
        if (! $rest) {
            return [];
        }
        $input = fn (array $w) => $c === 'engine_volume' ? Liters::format((int) ($w['engine_volume'] ?? 0)) : (string) ($w[$c] ?? '');
        $now = \App\Cars\Sources\Values::current($lane, $c);
        $mine = $now ? collect($known[$c] ?? [])->first(fn ($i) => \App\Cars\Sources\Values::same($c, (string) $i['key'], $now['key'])) : null;

        return [
            ...($now ? [['value' => $input($now['write']), 'label' => $now['label'], 'from' => $mine['from'] ?? 'сейчас', 'now' => true]] : []),
            ...array_map(fn ($i) => ['value' => $input($i['write']), 'label' => $i['label'], 'from' => $i['from'], 'now' => false], $rest),
        ];
    };
    $notesOf = fn (string $c) => collect($others($c))->mapWithKeys(fn ($i) => [(string) ($i['write'][$c] ?? '') => $i['from']])->all();
    // Марка и модель — первыми в списках справочников; модель без справочника (новая) — только «Парсингом» и шторкой.
    $carOptions = array_values(array_filter($others('model_id'), fn ($i) => ! empty($i['write']['brand_id'])));
    $brandNames = $carOptions ? \App\Cars\Brand::whereIn('id', array_column(array_column($carOptions, 'write'), 'brand_id'))->pluck('name', 'id') : collect();
    $modelNames = $carOptions ? \App\Cars\CarModel::whereIn('id', array_filter(array_map(fn ($i) => $i['write']['model_id'] ?? null, $carOptions)))->pluck('name', 'id') : collect();
    $brandPinned = collect($carOptions)->unique(fn ($i) => $i['write']['brand_id'])->map(fn ($i) => ['id' => $i['write']['brand_id'], 'label' => $brandNames[$i['write']['brand_id']] ?? '', 'hint' => $i['from']])->filter(fn ($p) => $p['label'] !== '')->values()->all();
    $modelPinned = collect($carOptions)->filter(fn ($i) => isset($modelNames[$i['write']['model_id'] ?? 0]))->map(fn ($i) => ['id' => $i['write']['model_id'], 'label' => $modelNames[$i['write']['model_id']], 'hint' => $i['from'],
        'brand' => ['id' => $i['write']['brand_id'], 'label' => $brandNames[$i['write']['brand_id']] ?? '']])->values()->all();
    $cells = collect($columns)->mapWithKeys(fn ($c) => [$c => $text($c)])->filter(fn ($v, $c) => ($v !== null && $v !== '') || $hintOf($c));
    // ПТС с пятнадцатью цифрами — электронный.
    $ptsLabel = fn ($v) => preg_match('/^\d{15}$/', preg_replace('/\s+/', '', (string) $v)) ? 'ЭПТС' : 'ПТС';
    $grid = $as === 'card' ? 'grid grid-cols-2 gap-3 @4xl:grid-cols-3' : 'grid grid-cols-[repeat(2,minmax(0,1fr))] gap-x-2 gap-y-2.5';
    $req = fn (string $c) => in_array($c, $required, true);
    $draft = $sale && $lane?->state === OfferState::Draft;
@endphp
<x-car.card :title="$title" :fold="$fold" :empty="$cells->isEmpty()" :as="$as" {{ $attributes }}>
    <x-slot:top>
        {{ $top }}
        {{-- variantSheets=false — шторки вариантов уже стоят на экране своим вызовом (окно «Наличия»: строки спорных полей ведут к ним),
             вторые с теми же id внутри закрытой шторки «Данные ТС» перехватывали бы `getElementById` (23.11.2026). --}}
        @if ($variantSheets)<x-car.variants :lane="$lane" :variants="$variants"/>@endif
    </x-slot:top>
    <x-slot:view>
        @if ($cells->isNotEmpty())
            <div class="{{ $grid }} !gap-y-2.5 leading-snug">
                @foreach ($cells as $c => $value)
                    <div @class(['min-w-0', 'col-span-2' => $c === 'vin'])>
                        <div class="field-label">{{ $c === 'pts' ? $ptsLabel($value) : CarFields::label($c, $lane) }}</div>
                        @if ($value !== null && $value !== '')
                            <div class="mt-0.5 break-words">
                                @if ($c === 'vin')<x-ui.vin-code :vin="$value" copy/>
                                @elseif (CarFields::kind($c) === 'code' || $c === 'plate')<x-ui.copy-code :value="$value" class="break-all"/>
                                @elseif (CarFields::kind($c) === 'tel')<x-ui.tel :value="$value" :text="$value"/>
                                @else{{ $value }}@endif
                            </div>
                        @endif
                        <x-car.variant-hint :v="$hintOf($c)" :car="$car?->id"/>
                    </div>
                @endforeach
            </div>
        @endif
    </x-slot:view>
    <div class="{{ $grid }}">
        @foreach ($columns as $c)
            @switch (CarFields::kind($c))
                @case ('vendor')
                    @if ($sale)
                        {{-- У опубликованного вендор ведёт маршрут и волны показа: модератор меняет его только в черновике.
                             Сменили вендора — «НДС поставщика» встаёт по нему (`vendor_vat_controller`). --}}
                        <div class="contents" data-controller="vendor-vat" data-vendor-vat-rates-value="{{ json_encode(once(fn () => \App\Vendors\Vendor::whereNotNull('supplier_vat')->pluck('supplier_vat', 'id')->all())) }}" data-action="change->vendor-vat#sync">
                            <x-ui.combobox name="vendor_id" label="Вендор" url="/reference/vendors" :create="auth()->user()->canManageCrm() ? '/reference/vendors' : null"
                                :value="$raw('vendor_id')" :text="$vendor?->name" :required="$req('vendor_id')"
                                :disabled="! auth()->user()->canManageCrm() && ! $draft"/>
                        </div>
                    @else
                        <x-ui.combobox name="vendor_id" label="Вендор" url="/reference/vendors" :value="$raw('vendor_id')" :text="$vendor?->name" :required="$req('vendor_id')"/>
                    @endif
                    @break
                @case ('vin')
                    <x-ui.vin :value="$raw('vin')" span="col-span-2 @4xl:col-span-1" :required="$req('vin')">
                        @if ($sale)
                            <x-slot:after><x-ui.eye-check name="show_vin" :checked="$lane->show_vin" label="Показывать VIN на сайте"/></x-slot:after>
                        @endif
                        <x-slot:hint><x-car.variant-hint :v="$hintOf($c)" :car="$car?->id"/><x-car.source-values :items="$sourcesOf($c)"/></x-slot:hint>
                    </x-ui.vin>
                    {{-- Такая ТС уже есть — строками под полями сразу при вводе (`twins_controller` у `x-car.blocks`). --}}
                    <div class="col-span-full flex flex-col gap-2 empty:hidden" data-twins-target="box"></div>
                    @break
                @case ('brand')
                    {{-- Марка уже стоит выше (`without`: «Цены» окна, когда без неё не выставить, 12.11.2026) — второй раз её нет. --}}
                    @if (in_array('brand_id', $without, true))
                        @break
                    @endif
                    <x-cars.brand-model :brand-id="$raw('brand_id')" :brand-text="$brand?->name" :model-id="$raw('model_id')" :model-text="$model?->name" :required="$req('brand_id')" :brand-placeholder="$car?->no_brand ? 'Марки нет' : null" :brand-pinned="$brandPinned" :model-pinned="$modelPinned">
                        <x-slot:hint><x-car.variant-hint :v="$hintOf('model_id')" :car="$car?->id"/></x-slot:hint>
                    </x-cars.brand-model>
                    @break
                @case ('model')
                    @break
                @case ('enum')
                    <x-ui.field :name="$name($c)" :label="CarFields::label($c)" :options="CarFields::enum($c)::options()" placeholder="—" :value="$raw($c) instanceof \BackedEnum ? $raw($c)->value : $raw($c)" :notes="$notesOf($c)">
                        <x-slot:hint><x-car.variant-hint :v="$hintOf($c)" :car="$car?->id"/></x-slot:hint>
                    </x-ui.field>
                    @break
                @case ('liters')
                    <x-ui.field :name="$c" :label="CarFields::label($c)" placeholder="1,6" :value="Liters::format($raw($c))">
                        <x-slot:hint><x-car.variant-hint :v="$hintOf($c)" :car="$car?->id"/><x-car.source-values :items="$sourcesOf($c)"/></x-slot:hint>
                    </x-ui.field>
                    @break
                @case ('tel')
                    <x-ui.field :name="$name($c)" :id="'v-'.$name($c)" :label="CarFields::label($c)" type="tel" :value="$raw($c)"/>
                    @break
                @default
                    @if ($c === 'claim_ref')
                        <x-ui.field :name="$name($c)" :label="CarFields::label($c, $lane)" :value="$raw($c)" :required="$req($c)" copy>
                            @if ($sale && $lane?->exists)
                                {{-- Мигторг ищет по вписанному номеру; у вендора, у которого бывает без номера (ТИТ), — «б/н». --}}
                                <x-slot:suffix>@if ($vendor?->claim_ref_optional && ! $raw($c))<button type="button" class="claim-none" data-controller="put" data-action="put#set" data-put-value-param="б/н">б/н</button>@else<x-offer.migtorg-field :offer="$lane"/>@endif</x-slot:suffix>
                            @endif
                        </x-ui.field>
                    @else
                        <x-ui.field :name="$name($c)" :label="CarFields::label($c)" :value="$raw($c)" :digits="CarFields::kind($c) === 'digits'" :copy="CarFields::kind($c) === 'code'" :required="$req($c)">
                        <x-slot:hint><x-car.variant-hint :v="$hintOf($c)" :car="$car?->id"/><x-car.source-values :items="$sourcesOf($c)"/></x-slot:hint>
                    </x-ui.field>
                    @endif
            @endswitch
        @endforeach
    </div>
</x-car.card>
