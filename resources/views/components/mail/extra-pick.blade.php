{{-- Доп. запрос поставщику в окне письма — кнопкой и шторкой со списком (01.12.2026, владелец: «невозможно набирать
     текст письма из-за того, сколько всего напихали»; «открывающимся в отдельном окне списком с поиском, где галочками выбираешь
     нужное», «как выбор менеджеров, кому показывать»). Лаймовая кнопка «Доп. запрос» справа на первой строке текста, нажатие — шторка: «Просит …»,
     «Найти», строки с галочкой, у шаблона с городом — варианты города под ним и «Другой город». Письмо собирается заново один
     раз, по «Готово» (`compose_requests_controller#apply`: `pick[]` и `city` к адресу окна). Галочки шторки — не поля письма
     (`data-form-free`, без `name`). --}}
@props(['picked', 'all', 'city' => null, 'want' => null, 'frame' => 'letters-frame'])
@php
    use App\Offers\ExtraRequest;
    $pickedIds = $picked->pluck('id')->all();
    $cityT = ExtraRequest::cityTemplate($all);
    $choices = collect($cityT?->choices ?? [])->map(fn ($c) => (string) $c)->all();
    $other = $city !== null && $city !== '' && ! in_array($city, $choices, true) ? $city : '';
    $key = fn (string $s) => str_replace('ё', 'е', mb_strtolower($s));
    $sheet = 'extra-pick-'.$frame;
@endphp
<div class="contents" data-controller="sheet compose-requests" data-compose-requests-frame-value="{{ $frame }}"
     data-compose-requests-base-value="{{ request()->fullUrlWithQuery(['pick' => null, 'city' => null]) }}"
     data-compose-requests-picks-value="{{ json_encode(array_map('strval', $pickedIds)) }}" data-compose-requests-city-value="{{ (string) $city }}">
    {{-- Лаймовой кнопкой справа на первой строке текста (владелец выбрал из вариантов; строку с отмеченным в шапке снял: «два раза
         одно и то же» — что отмечено, видно в тексте письма), число — сколько отмечено. --}}
    <button type="button" class="compose-extra" data-action="sheet#open"><x-ui.icon name="plus" class="size-4"/><span>Доп. запрос</span>@if ($picked->isNotEmpty())<span class="compose-extra-n">{{ $picked->count() }}</span>@endif</button>
    <x-ui.sheet :id="$sheet" title="Доп. запрос" class="sheet-steady">
        <div class="flex flex-col gap-3" data-form-free>
            @if ($want)
                <p class="text-sm text-ink-muted">Просит {{ $want->wanter?->shortName() ?? 'менеджер' }}: {{ \App\Offers\ExtraWant::words($want, lower: true) }}@if ($want->comment), «{{ $want->comment }}»@endif</p>
            @endif
            <div class="toolbar-search search-field">
                <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
                <input type="search" placeholder="Найти" autocomplete="off" aria-label="Найти запрос" data-compose-requests-target="search" data-action="input->compose-requests#filter">
            </div>
            <div class="list" data-compose-requests-target="list">
                @foreach ($all as $t)
                    @php $isCity = $cityT && $t->id === $cityT->id; @endphp
                    <label class="row row-check" data-extra-option data-name="{{ $key($t->name.' '.$t->body) }}">
                        <span class="min-w-0 flex-1">{{ $t->name }}</span>
                        <span class="check"><input type="checkbox" value="{{ $t->id }}" @checked(in_array($t->id, $pickedIds, true)) data-compose-requests-target="option"
                            @if ($isCity) data-city-option data-action="change->compose-requests#cities" @endif></span>
                    </label>
                    @if ($isCity)
                        {{-- Город — сразу под своей строкой, пока она отмечена. --}}
                        <div class="extra-cities" data-compose-requests-target="cities" @unless (in_array($t->id, $pickedIds, true)) hidden @endunless>
                            @foreach ($choices as $c)
                                <label class="row row-check extra-city">
                                    <span class="min-w-0 flex-1">{{ $c }}</span>
                                    <span class="check"><input type="radio" value="{{ $c }}" @checked($city === $c) data-compose-requests-target="city" data-action="change->compose-requests#chose"></span>
                                </label>
                            @endforeach
                            <div class="row extra-city">
                                <input type="text" class="extra-city-input" placeholder="Другой город: в Казани" value="{{ $other }}" autocomplete="off" aria-label="Другой город"
                                       data-compose-requests-target="other" data-action="input->compose-requests#typed keydown.enter->compose-requests#apply:prevent">
                            </div>
                        </div>
                    @endif
                @endforeach
                <p class="row text-sm text-ink-muted" data-extra-empty hidden>Ничего не нашли</p>
            </div>
        </div>
        <x-ui.sheet-foot type="button" foot="mt-4" data-action="compose-requests#apply">Готово</x-ui.sheet-foot>
    </x-ui.sheet>
</div>
