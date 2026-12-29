{{-- Шторка админа «Новая цена сделки» (28.12.2026, макет `notes/mockups/price-talk-2026-12-28.html`, `Offers\PriceTalk`): поле пустое —
     «Спросить у менеджера», цена вписана — «Предложить N ₽»; в ответ на цену менеджера (`talk`) — «Контрпредложение», пустым не
     отправить. Вознаграждение и подбор здесь не спрашиваем: их делят один раз, когда цену приняли (`x-deal.price-final-sheet`).
     Открывает событие `{id}:open`. --}}
@props(['deal', 'id', 'talk' => null])
@php
    use App\Offers\PriceTalk;
    use App\Support\Money;
    $sum = (int) $deal->salePrice();
    $cost = (int) $deal->cost;
    $hints = collect([10000, 20000, 50000])->filter(fn ($cut) => $sum - $cut >= $cost && (! $talk || $sum - $cut > $talk->price))
        ->mapWithKeys(fn ($cut) => ['−'.Money::nums($cut) => $sum - $cut])->all();
@endphp
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" :title="$talk ? 'Контрпредложение' : 'Новая цена сделки'">
        <form method="post" action="{{ PriceTalk::url($deal) }}" class="flex flex-col gap-4" data-turbo-frame="_top" data-put-scope data-controller="price-talk"
            data-price-talk-min-value="{{ $cost }}" data-price-talk-max-value="{{ $sum }}" @if ($talk) data-price-talk-over-value="{{ $talk->price }}" @else data-price-talk-empty-value="Спросить у менеджера" @endif>
            @csrf
            <input type="hidden" name="do" value="{{ $talk ? 'counter' : 'open' }}">
            @if ($talk)<input type="hidden" name="talk" value="{{ $talk->id }}"><input type="hidden" name="seen" value="{{ $talk->price }}">@endif
            <div class="list">
                <div class="row sale-row"><span class="sale-row-label">Сейчас в сделке</span><span class="sale-row-value nums">{{ Money::rub($sum) }}</span></div>
                @if ($talk)
                    <div class="row sale-row"><span class="sale-row-label">Предложил менеджер</span><span class="sale-row-value nums">{{ Money::rub($talk->price) }}</span></div>
                @endif
                <div class="row sale-row"><span class="sale-row-label">Закупочная</span><span class="sale-row-value nums">{{ Money::rub($cost) }}</span></div>
            </div>
            <x-ui.field name="price" label="Цена, ₽" :id="$id.'-price'" :sheet="$id" data-price-talk-target="input" data-action="input->price-talk#update">
                <x-slot:hint><p class="field-error" data-price-talk-target="error" hidden></p></x-slot:hint>
            </x-ui.field>
            <x-offer.price-hints :hints="$hints" field="price"/>
            <x-ui.sheet-foot type="submit" class="nums" data-price-talk-target="submit">{{ $talk ? 'Предложить' : 'Спросить у менеджера' }}</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
