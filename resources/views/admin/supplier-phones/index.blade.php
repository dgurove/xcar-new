{{-- «Настройки → Номера поставщиков» (03.12.2026, `Admin\SupplierPhoneController`, `Offers\SupplierPhones`): реестр номеров сотрудников
     поставщиков — из подписей писем, у адреса поставщика, повтором по разным машинам и отмеченные руками. Менеджеру они не уходят
     никогда; контакты вендоров, филиалов подписания и сотрудники b2b считаются сами и здесь не перечислены. Строка — шторка со
     «Снять отметку». --}}
@php
    use App\Offers\SupplierPhones;
    use App\Support\Ago;
    use App\Support\Phone;
@endphp
<x-ui.cabinet title="Номера поставщиков">
    <div class="contents" data-controller="sheet">
        <div class="list">
            <x-ui.sheet-row><span class="flex-1 text-accent-text">Добавить номер</span><x-ui.chevron/></x-ui.sheet-row>
        </div>
        <x-ui.sheet id="supplier-phone-new" title="Номер поставщика">
            <form method="post" action="/settings/supplier-phones" class="flex flex-col gap-4">
                @csrf
                <div class="fields">
                    <x-ui.field name="phone" label="Телефон" id="supplier-phone-new-phone" required/>
                    <x-ui.field type="select" name="vendor_id" label="Поставщик" id="supplier-phone-new-vendor" :options="['' => 'Не знаем'] + $vendors->pluck('name', 'id')->all()"/>
                </div>
                <x-ui.sheet-foot>Добавить</x-ui.sheet-foot>
            </form>
        </x-ui.sheet>
    </div>

    <h2 class="list-head mt-6">Номера <span class="nums font-normal text-ink-muted">{{ $rows->total() }}</span></h2>
    @if ($rows->isEmpty())
        <x-ui.empty line>Номеров пока нет</x-ui.empty>
    @else
        <div class="list">
            @foreach ($rows as $r)
                <div class="contents" data-controller="sheet">
                    <x-ui.sheet-row>
                        <span class="min-w-0 flex-1">
                            <span class="block">{{ Phone::format($r->phone) }}</span>
                            <span class="row-sub truncate">{{ $r->vendor ?? 'поставщик не известен' }}, {{ SupplierPhones::SOURCES[$r->source] ?? $r->source }}</span>
                        </span>
                        <span class="shrink-0 text-sm text-ink-muted nums">{!! Ago::html(\Illuminate\Support\Carbon::parse($r->created_at), words: false) !!}</span>
                    </x-ui.sheet-row>
                    <x-ui.sheet :id="'supplier-phone-'.$r->id" :title="Phone::format($r->phone)">
                        <div class="list">
                            <div class="row justify-between gap-4"><span>Поставщик</span><span class="text-ink-muted">{{ $r->vendor ?? 'не известен' }}</span></div>
                            <div class="row justify-between gap-4"><span>Откуда</span><span class="text-ink-muted">{{ SupplierPhones::SOURCES[$r->source] ?? $r->source }}</span></div>
                            @if ($r->sender)<div class="row justify-between gap-4"><span class="shrink-0">Письмо от</span><span class="min-w-0 truncate text-ink-muted">{{ $r->sender }}</span></div>@endif
                            @if ($r->user)<div class="row justify-between gap-4"><span>Отметил</span><span class="text-ink-muted">{{ $r->user }}</span></div>@endif
                        </div>
                        <form method="post" action="/settings/supplier-phones/{{ $r->phone }}" class="mt-4" data-turbo-confirm="Вы уверены?" data-turbo-confirm-text="Номер снова сможет попасть менеджеру в контакты владельца">
                            @csrf @method('delete')
                            <button class="btn btn-quiet w-full text-danger" data-turbo-confirm-label="Да, снять отметку" data-turbo-confirm-danger>Снять отметку</button>
                        </form>
                    </x-ui.sheet>
                </div>
            @endforeach
        </div>
        <x-ui.pager :of="$rows"/>
    @endif
</x-ui.cabinet>
