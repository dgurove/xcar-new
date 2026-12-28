{{-- Доп. запрос поставщику в окне письма — кнопкой и шторкой со списком (01.12.2026, владелец: «невозможно набирать
     текст письма из-за того, сколько всего напихали»; «открывающимся в отдельном окне списком с поиском, где галочками выбираешь
     нужное», «как выбор менеджеров, кому показывать»). Лаймовая кнопка «Доп. запрос» справа на первой строке текста, нажатие — шторка: «Просит …»,
     «Найти», строки с галочкой, у шаблона с городом — варианты города под ним и «Другой город». Письмо собирается заново один
     раз, по «Готово» (`compose_requests_controller#apply`: `pick[]` и `city` к адресу окна). Галочки шторки — не поля письма
     (`data-form-free`, без `name`).
     Новый вариант — прямо здесь (15.12.2026, владелец: начальнику «влом в кабинет идти», «он гуманитарий»; выбрал из макетов А + В):
     первой строкой «Новый запрос», набрали в поиске и не нашли — та же строка «Добавить «…»»; нажатие — экран той же шторки с одним
     полем «Что попросить» (без «Просьба» в поле — «место съедает», владелец) и строкой, как ляжет в письмо; «Добавить» —
     `POST /work/mail/requests` (`AddExtraRequest`), строка встаёт отмеченной. Строка заголовка своя (`bare`): у экрана добавления «‹». --}}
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
     data-compose-requests-base-value="{{ request()->fullUrlWithQuery(['extra' => 1, 'picked' => 1, 'pick' => null, 'city' => null]) }}"
     data-compose-requests-add-value="{{ url('/work/mail/requests') }}"
     data-compose-requests-picks-value="{{ json_encode(array_map('strval', $pickedIds)) }}" data-compose-requests-city-value="{{ (string) $city }}">
    {{-- Лаймовой кнопкой справа на первой строке текста (владелец выбрал из вариантов; строку с отмеченным в шапке снял: «два раза
         одно и то же» — что отмечено, видно в тексте письма), число — сколько отмечено. --}}
    <button type="button" class="compose-extra" data-action="sheet#open"><x-ui.icon name="add" class="size-4"/><span>Доп. запрос</span>@if ($picked->isNotEmpty())<span class="compose-extra-n">{{ $picked->count() }}</span>@endif</button>
    <x-ui.sheet :id="$sheet" bare class="sheet-steady">
        <div class="sheet-bar mb-4 flex items-center justify-between gap-3">
            <h2 class="flex min-w-0 flex-1 items-center gap-1 text-lg"><button type="button" class="-my-2 -ml-1.5 flex h-8 items-center text-ink-muted" data-compose-requests-target="back" data-action="compose-requests#back" aria-label="Назад" hidden><x-ui.icon name="back" class="size-5"/></button><span data-compose-requests-target="title">Доп. запрос</span></h2>
            <button type="button" class="sheet-close ml-auto" data-action="sheet#close" aria-label="Закрыть"><x-ui.icon name="close" class="size-[18px]"/></button>
        </div>
        <div class="flex flex-col gap-3" data-form-free data-compose-requests-target="pick">
            @if ($want)
                <p class="text-sm text-ink-muted">Просит {{ $want->wanter?->shortName() ?? 'менеджер' }}: {{ \App\Offers\ExtraWant::words($want, lower: true) }}@if ($want->comment), «{{ $want->comment }}»@endif</p>
            @endif
            <div class="toolbar-search search-field max-w-none">
                <x-ui.icon name="search" class="size-4 shrink-0 text-ink-muted"/>
                <input type="search" placeholder="Найти или добавить" autocomplete="off" aria-label="Найти или добавить запрос" data-compose-requests-target="search"
                       data-action="input->compose-requests#filter keydown.enter->compose-requests#enter:prevent">
            </div>
            <div class="list" data-compose-requests-target="list">
                <button type="button" class="row w-full text-left" data-compose-requests-target="adder" data-action="compose-requests#compose">
                    <x-ui.row-icon name="add" tone="accent"/>
                    <span class="min-w-0 flex-1 text-accent-text truncate" data-compose-requests-target="adderText">Новый запрос</span>
                </button>
                @foreach ($all as $t)
                    @php $isCity = $cityT && $t->id === $cityT->id; @endphp
                    <label class="row row-check" data-extra-option data-name="{{ $key($t->name.' '.$t->body) }}" data-title="{{ $key((string) $t->name) }}" data-phrase="{{ $key(ExtraRequest::tidy((string) $t->body)) }}">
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
            </div>
        </div>
        {{-- Экран «Новый запрос»: одно поле, под ним — как ляжет в письмо. --}}
        <div class="flex flex-col gap-3" data-form-free data-compose-requests-target="pane" hidden>
            <div class="field field-text">
                <label for="{{ $sheet }}-phrase" class="field-label">Что попросить</label>
                <input id="{{ $sheet }}-phrase" type="text" class="field-input" placeholder="прислать фото VIN" autocomplete="off" maxlength="300" enterkeyhint="done"
                       data-compose-requests-target="phrase" data-action="input->compose-requests#preview keydown.enter->compose-requests#add:prevent">
                <p class="field-error" data-compose-requests-target="error" hidden></p>
            </div>
            <div>
                <p class="text-sm text-ink-muted">Так будет в письме</p>
                <p class="mt-0.5" data-compose-requests-target="sample">Просьба …</p>
            </div>
        </div>
        <div data-compose-requests-target="doneFoot"><x-ui.sheet-foot type="button" foot="mt-4" data-action="compose-requests#apply">Готово</x-ui.sheet-foot></div>
        <div data-compose-requests-target="addFoot" hidden><x-ui.sheet-foot type="button" foot="mt-4" data-action="compose-requests#add">Добавить</x-ui.sheet-foot></div>
    </x-ui.sheet>
</div>
