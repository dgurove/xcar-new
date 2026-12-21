{{-- Куда ехать — строками плашки `.list` (21.12.2026, владелец: «покупатели не знают, что такое „Краснопутиловская“», «кнопка
     „Маршрут“ непонятна»): адрес без названия стоянки и «Скопировать» справа; ниже «Маршрут в картах» — шторка с выбором
     приложения (`Yard::routes`: Яндекс Карты, 2ГИС, Google Карты, Apple Карты). `open` — шторка открыта сразу (`?maps=1` из
     письма с QR-кодом). --}}
@props(['yard', 'open' => false])
@if ($yard)
    @php $address = $yard->fullAddress(); $sheet = 'maps-'.$yard->id; @endphp
    <div class="row copy-box pr-14" data-controller="copy" data-copy-text-value="{{ $address }}" data-copy-done-value="Адрес скопирован">
        <span class="min-w-0 flex-1">{{ $address }}</span>
        <x-ui.copy-button/>
    </div>
    <div class="contents" data-controller="sheet">
        <button type="button" class="row w-full gap-3 text-left" data-action="sheet#open">
            <x-ui.icon name="place" class="size-6 shrink-0 text-accent-text"/>
            <span class="min-w-0 flex-1">Маршрут в картах</span>
            <x-ui.icon name="next" class="size-4 shrink-0 text-ink-faint"/>
        </button>
        <x-ui.sheet :id="$sheet" title="Маршрут в картах" :open="$open">
            <div class="list">
                @foreach ($yard->routes() as $app => $url)
                    <a href="{{ $url }}" target="_blank" rel="noopener" class="row justify-between gap-3"><span>{{ $app }}</span><x-ui.icon name="next" class="size-4 shrink-0 text-ink-faint"/></a>
                @endforeach
            </div>
        </x-ui.sheet>
    </div>
@endif
