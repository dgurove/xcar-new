{{-- Карточка вендора на парковке: заголовок — имя, под ним одной строкой состояние (тип, «не работаем», чего не
     хватает), пилюли Обзор · Контакты · Тарифы · Деньги лентой (не переносятся), «Изменить» — круглой кнопкой справа
     от чипов, шторкой по группам. Условия продажи и маршруты — в CRM, ссылкой в обзоре. --}}
@php
    // «Изменить» — условия, реквизиты, адреса вендора: только админу; управляющий правит контакты.
    $manage = auth()->user()->isParkAdmin();
    $noBank = $vendor->kind->billable() && ! \App\Billing\Party::forVendor($vendor, false)->billable();
@endphp
<x-ui.shell :title="$vendor->name" :back="['Вендоры', '/vendors']">
    <x-slot:lead><x-vendor.logo :vendor="$vendor"/></x-slot:lead>
    <div class="max-w-3xl">
        <div class="-mt-2 mb-4 flex items-center gap-1.5">
            <div class="flex min-w-0 flex-1 flex-wrap gap-1.5">
            <x-ui.state :tone="$vendor->is_active ? 'plain' : 'closed'">{{ $vendor->is_active ? $vendor->kind->label() : 'не работаем' }}</x-ui.state>
            @if ($noBank)<x-ui.state tone="urgent">нет реквизитов для счёта</x-ui.state>@endif
            @if ($vendor->agreementExpired())<x-ui.state tone="danger">договор истёк</x-ui.state>@endif
            @if ($vendor->release_by_qr)<x-ui.state tone="soft">выдача по QR</x-ui.state>@endif
            </div>
            @if ($manage)<button type="button" class="btn btn-quiet btn-round shrink-0" data-controller="emit" data-action="emit#send" data-emit-event-param="vendor-form:open" aria-label="Изменить"><x-ui.icon name="edit" class="size-5"/></button>@endif
        </div>
        <x-ui.segments class="mb-5">
            @foreach ($pills as $key => $label)
                <x-ui.seg :href="$base.($key === 'overview' ? '' : '?pill='.$key)" :current="$pill === $key" data-turbo-action="replace">{{ $label }}</x-ui.seg>
            @endforeach
        </x-ui.segments>
        @if ($errors->has('vendor'))<p class="field-error mb-4">{{ $errors->first('vendor') }}</p>@endif
        @include('park.vendors.'.$pill)
    </div>
    @if ($manage)
        @include('park.vendors.form')
    @endif
</x-ui.shell>
