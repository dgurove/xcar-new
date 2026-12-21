{{-- Partner XCAR (07.11.2026): черновики вендора поставщика без закупочной цены — таблицей, как CRM «Без закупочной».
     Цена — прямо в строке (08.11.2026): Enter сохраняет, уходит к нам — «Отправить» у строки или «Отправить N» над списком;
     нажатие по строке — редактор; «+ Новое» — окно «Номер убытка» (`OfferController::find`).
     Вписал цену — строка уходит. Шапки нет: справа от заголовка — аватар с меню (`x-ui.me-menu`). --}}
<x-ui.shell title="Предложения" :count="$offers->total()" :detail="$detail ?? null">
    <x-slot:actions class="!w-auto ml-auto"><x-ui.me-menu/></x-slot:actions>
    <x-ui.toolbar :sort="$sort" name="partner-offers" :facets="$facets" search="Номер, марка, VIN">
        <x-slot:actions>
            <div class="contents" data-controller="sheet">
                {{-- Вписанные, но не отправленные (08.11.2026) — «Отправить N» главной кнопкой; число правит `price_row`. --}}
                <form method="post" action="/offers/send" class="contents" data-partner-send-all @if (! $waiting) hidden @endif>@csrf
                    <button class="btn btn-s btn-accent shrink-0 rounded-full"><x-ui.icon name="send" class="size-4"/><span>Отправить <span class="nums" data-partner-waiting>{{ $waiting }}</span></span></button>
                </form>
                <button type="button" @class(['btn btn-s shrink-0 rounded-full', 'btn-accent' => ! $waiting, 'btn-quiet' => $waiting]) data-partner-new data-action="sheet#open"><x-ui.icon name="add" class="size-4"/><span>Новое</span></button>
                <x-ui.sheet id="claim-find" title="Новое предложение">
                    <form data-ready method="post" action="/offers/find" class="flex flex-col gap-3">
                        @csrf
                        <div class="fields">
                            <x-ui.field name="claim_ref" label="Номер убытка" :value="old('claim_ref')" required autocomplete="off"/>
                        </div>
                        <x-ui.sheet-foot>Дальше</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        </x-slot:actions>
    </x-ui.toolbar>

    <div class="mt-6" id="list">
        @if ($offers->isEmpty())
            <x-ui.empty>{{ $searching ? 'Ничего не нашлось' : 'Все цены вписаны' }}</x-ui.empty>
        @else
            @php $columns = \App\Http\Partner\OfferController::table($terms->count() > 1); @endphp
            <x-ui.table :table="$columns" id="partner-offers" :view="\App\Support\ListView::TABLE" :portion="$offers">
                <x-slot:head><x-table.head :table="$columns" :sort="$sort"/></x-slot:head>
                @foreach ($offers as $offer)@include('partner.offers.row', ['offer' => $offer, 'table' => $columns, 'covers' => $covers, 'terms' => $terms])@endforeach
            </x-ui.table>
        @endif
    </div>
</x-ui.shell>
