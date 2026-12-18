{{-- «Оплата сделки» страницей — шторка строки «Оплат» XCAR Pay (`OfferController::money`, 22.11.2026): название и коды, фото —
     блоками, как в окне машины (11.12.2026, начальник), тело —
     `admin/car/money-body`, «Открыть сделку» — страница машины в той же шторке. --}}
@php [$statusWord, $statusTone] = $car->status(); @endphp
<x-ui.shell :title="$offer->titleWithYear()" copy-title cache="no-cache" narrow>
    <x-slot:badge><span class="title-state {{ $statusTone }}">{{ $statusWord }}</span></x-slot:badge>
    <div class="flex flex-col gap-4">
        <div class="marks-row flex flex-wrap items-center gap-1.5"><x-car.codes :offer="$offer"/></div>
        @include('admin.offers.detail-photos')
        @include('admin.car.money-body')
        <a href="/offers/{{ $n }}" class="btn btn-quiet w-full">Открыть сделку<x-ui.chevron class="ml-1"/></a>
    </div>
    {{-- Окно письма (18.12.2026): «Отправить поставщику» у договора и нового документа об оплате открывают его (`letters:open`). --}}
    <x-mail.window :title="$offer->titleWithYear()"/>
</x-ui.shell>
