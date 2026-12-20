{{-- Колонки страницы машины — одна дверь на CRM (`admin/offers/edit`) и парковку (`park/vehicles/show`), 20.12.2026 (владелец: «к
     единым дверям… чтобы лишнего кода не было»; до того у парковки была своя сетка). ПК (контейнер от 56rem): слева `main`, справа
     `aside` шириной 22rem. Уже — одна колонка: обе обёртки `contents`, блоки встают по своим `order-*` (что первым на телефоне —
     `order-first` у блока). Ширина — по контейнеру (@container): с открытой справа шторкой документов страница в одну колонку. --}}
<div class="@container">
    <div class="grid grid-cols-1 items-start gap-4 @4xl:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="contents @4xl:col-start-1 @4xl:row-start-1 @4xl:flex @4xl:min-w-0 @4xl:flex-col @4xl:gap-4">{{ $main }}</div>
        <div class="contents @4xl:col-start-2 @4xl:row-start-1 @4xl:flex @4xl:flex-col @4xl:gap-4">{{ $aside }}</div>
    </div>
</div>
