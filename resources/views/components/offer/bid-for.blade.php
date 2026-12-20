{{-- «+ Подтверждение» (05.10.2026 «+ За менеджера», владелец: менеджер без интернета): сотрудник вносит подтверждение сам — за кого,
     для покупателя ценой или в гараж, комментарий. Встаёт в список с «внёс …», принимают обычным «Принять» (`PlaceBidFor`, в обход
     приёма и порога). В подсказке поля цены — минимальная, от которой отталкиваться.
     07.10.2026: «для покупателя / в гараж» сверху, поля строками (.fields), кнопка .sheet-foot. 15.10.2026: «за кого» первой строкой —
     первый вопрос, и подсказки на телефоне встают вверху листа, а не у клавиатуры.
     08.12.2026 (владелец: «подтверждение на себя, чтобы висело одним из подтверждений с возможностью принять»; Андрей брал Changan под
     себя через «За менеджера»): «За кого» — «Себе» первой строкой (`whom=self`, `Bid::isOurs`), дальше менеджеры; вносят админ и
     модератор, принимает админ. «Себе» — для покупателя ценой или в гараж («Взяли под себя»). --}}
@props(['offer', 'cap' => false, 'head' => false])
{{-- head — лаймовым словом в правом верхнем углу карточки «Подтверждения» (слот `actions`, 23.11.2026, владелец: «как „+ Добавить“
     у документов»); тогда кнопку решает сам: сотрудник со сделками и предложение в продаже или продано (то же, что `$add` в `admin.offers.bids`). --}}
@if (! $head || (auth()->user()?->canEditDeals() && $offer->takesStaffEntries()))
@php
    $id = 'bid-for-'.$offer->number;
    $min = $offer->minBid();
    $mine = old('bid_for') == $offer->id;
    $whom = $mine ? old('whom', 'manager') : 'manager';
@endphp
<div class="contents" data-controller="sheet">
    {{-- Справа в подписи группы «Резерв» (cap) или кнопкой справа под списком (19.11.2026, владелец: «кнопки слева — бред»). --}}
    <button type="button" {{ $attributes->class($head ? 'letters-act' : ($cap ? 'list-cap-act' : 'btn btn-s btn-quiet gap-1.5')) }} data-action="sheet#open"><x-ui.icon name="add" class="size-4"/>Подтверждение</button>
    {{-- Шторка — фоном на странице и в окне машины (`DeferredSheets`, 20.12.2026). --}}
    @php $bidOpen = $errors->hasAny(['manager_id', 'amount']) && $mine; @endphp
    @if ($held = \App\Offers\DeferredSheets::hold($id, 'offer.bid-for', [], $bidOpen))
    {{ $held }}
    @else
    <x-ui.sheet :id="$id" title="Внести подтверждение" :open="$bidOpen">
        <form method="post" action="/offers/{{ $offer->number }}/confirmations" class="flex flex-col gap-3" data-controller="reveal give-to" data-action="people:picked->give-to#whom">
            @csrf<input type="hidden" name="bid_for" value="{{ $offer->id }}">
            {{-- За кого — скрытым радио `whom` (ставит `give-to#whom` по строке списка); не `x-ui.segment`: тот вёл бы `reveal` и прятал цену. --}}
            <div hidden><input type="radio" name="whom" value="manager" @checked($whom !== 'self')><input type="radio" name="whom" value="self" @checked($whom === 'self')></div>
            <x-ui.segment name="kind" :options="['buyer' => 'Для покупателя', 'garage' => 'В гараж']" :value="$mine ? old('kind', 'buyer') : 'buyer'" pick/>
            <div class="fields">
                <x-people.pick name="manager_id" label="За кого" kind="manager" :people="\App\Support\People::managers()" title="За кого" placeholder="Выбрать"
                    none="{{ \App\Offers\Bid::OURS }}" none-holder="self" :none-chosen="$whom === 'self'" :value="$mine ? old('manager_id') : null" search/>
                <div class="contents" data-reveal-target="pane" data-reveal-key="buyer" @if ($mine && old('kind') === 'garage') hidden @endif>
                    <x-ui.field name="amount" label="Цена, ₽" :value="$mine ? old('amount') : null"
                        :placeholder="$min ? 'Минимальная '.\App\Support\Money::nums($min) : null" id="{{ $id }}-amount"/>
                </div>
                <x-ui.field name="comment" label="Комментарий" :value="$mine ? old('comment') : null" placeholder="Звонил, без интернета" id="{{ $id }}-comment"/>
            </div>
            <x-ui.sheet-foot type="submit">Внести подтверждение</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
    @endif
</div>
@endif
