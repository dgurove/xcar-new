{{-- «Наличие»: пилюли «На парковке», «Выданы», «Все» (выданные — архив дел под месяцами выдачи, свежие сверху, свои столбцы).
     Параметры — окном «Фильтр», как в CRM (02.12.2026, `VehicleController::facets`): когда принята и выдана, вендор, город,
     парковка, тип, марка, модель, дней, счёт; «Без ставки» — красной пилюлей рядом. Лупа ищет по ходу набора (по всем
     состояниям) и адрес не меняет; вид — таблица с карточкой или карточки. Справа — «Скачать»: тот же список с тем же
     фильтром файлом (сверка с вендором). --}}
@php use App\Support\ListView; $shelvable = ($grouped ?? false) || ($byMonth ?? false); $view = ListView::pick(request(), $vehicles->total(), shelves: $shelvable); @endphp
<x-ui.shell title="Наличие" :count="$vehicles->total()" :detail="$detail" :phone-heading="false">
    @php
        // «По парковкам» (12.10.2026, владелец): по умолчанию разбивать; выключили — плоский список, парковка в строке.
        $flatUrl = fn (bool $flat) => request()->fullUrlWithQuery(['flat' => $flat ? '1' : '', 'peek' => null, 'page' => null]);
        $toggles = $preset === 'out' ? [] : [['По парковкам', $flatUrl(! ($flat ?? false)), ! ($flat ?? false)]];
    @endphp
    <x-ui.toolbar :sort="$sort" :pills="$presets" :pill="$preset" pill-param="preset" :counts="$counts" name="vehicles" :facets="$facets" window :sort-toggles="$toggles"
                  search="Номер, VIN, госномер, СТС, марка" search-target="#cars" :q="$q">
        <x-slot:extra><x-ui.view-switch :current="$view" :views="$shelvable ? ListView::SHELVED : ListView::ALL"/></x-slot:extra>
        @if (auth()->user()->parkMoney())
            <x-slot:actions>
                <a href="/cars/export?{{ http_build_query(request()->except(['peek', 'page'])) }}" class="btn btn-s btn-quiet btn-round shrink-0" download data-turbo="false" data-controller="file" data-action="file#share" data-file-name="Машины" aria-label="Скачать таблицей" title="Скачать таблицей"><x-ui.icon name="download" class="size-5"/></a>
            </x-slot:actions>
        @endif
    </x-ui.toolbar>
    {{-- Указали парковку в карточке последней ТС без неё — тост вместо следующей (`detail#advance`). --}}
    <span data-advance-done hidden>ТС без парковки больше нет</span>
    <div class="mt-4" id="cars">@include('park.vehicles.list')</div>
    {{-- Окно писем для строк «Письма» в карточке ТС. --}}
    <x-mail.window/>
    <x-park.act-window/>
</x-ui.shell>
