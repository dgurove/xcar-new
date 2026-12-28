{{-- Шторка менеджера «Назвать цену» (28.12.2026, `Offers\PriceTalk`): на вопрос XCAR и на нашу цену. Закупочной здесь нет и предел её не
     выдаёт: ниже суммы сделки, а на нашу цену — ниже нашей. --}}
@props(['deal', 'talk', 'id'])
@php
    use App\Offers\PriceTalk;
    use App\Support\Money;
    $offered = $talk->state === PriceTalk::OFFERED;
@endphp
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" :title="$offered ? 'Контрпредложение' : 'Назвать цену'">
        <form method="post" action="/deals/{{ $deal->id }}/price-talk" class="flex flex-col gap-4" data-turbo-frame="_top" data-controller="price-talk"
            data-price-talk-max-value="{{ $offered ? $talk->price : $talk->amount_was }}">
            @csrf
            <input type="hidden" name="do" value="price"><input type="hidden" name="talk" value="{{ $talk->id }}"><input type="hidden" name="seen" value="{{ $talk->price }}">
            <div class="list">
                <div class="row sale-row"><span class="sale-row-label">Сейчас в сделке</span><span class="sale-row-value nums">{{ Money::rub($talk->amount_was) }}</span></div>
                @if ($offered)
                    <div class="row sale-row"><span class="sale-row-label">Предлагает XCAR</span><span class="sale-row-value nums">{{ Money::rub($talk->price) }}</span></div>
                @endif
            </div>
            <x-ui.field name="price" label="Цена, ₽" :id="$id.'-price'" :sheet="$id" data-price-talk-target="input" data-action="input->price-talk#update">
                <x-slot:hint><p class="field-error" data-price-talk-target="error" hidden></p></x-slot:hint>
            </x-ui.field>
            <x-ui.sheet-foot type="submit" class="nums" data-price-talk-target="submit">Предложить</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
