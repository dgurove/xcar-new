{{-- «Новая цена» первой строкой «Продажи» (28.12.2026, `Offers\PriceTalk`): на чём остановились и, когда ход наш, те же кнопки, что под
     сообщением чата (`x-chat.price-keys`). Кнопки — админу: цену решает он. --}}
@props(['deal', 'talk'])
@php
    use App\Offers\PriceTalk;
    use App\Support\Money;
    $act = auth()->user()?->canManageCrm() && ! $talk->hisTurn();
    $id = 'price-sale-'.$talk->id.'-'.$talk->state;
    $low = $talk->state === PriceTalk::PROPOSED && ! $talk->acceptable();
@endphp
<div class="list mb-3">
    <div class="row sale-row"><span class="sale-row-label">Новая цена</span><span class="sale-row-value nums">{{ $talk->word() }}@if ($low)<span class="block text-danger">Ниже закупочной</span>@endif</span><x-ui.chevron-space/></div>
</div>
@if ($act)
    <div class="mb-4 flex flex-wrap gap-2">
        @if ($talk->acceptable())
            <button type="button" class="btn btn-accent btn-s" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-final:open">{{ $talk->state === PriceTalk::AGREED ? 'Вознаграждение и подбор…' : 'Принять…' }}</button>
        @endif
        @if ($talk->state === PriceTalk::PROPOSED)
            <button type="button" class="btn btn-quiet btn-s" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}-own:open">Контрпредложение…</button>
        @endif
        @if ($talk->state === PriceTalk::PROPOSED)
            <x-deal.price-talk-keep :deal="$deal" :talk="$talk" class="contents"><button class="btn btn-quiet btn-s nums">Оставить {{ Money::rub($talk->amount_was) }}</button></x-deal.price-talk-keep>
        @endif
    </div>
    @if ($talk->acceptable())<x-deal.price-final-sheet :deal="$deal" :talk="$talk" :id="$id.'-final'"/>@endif
    @if ($talk->state === PriceTalk::PROPOSED)<x-deal.price-talk-sheet :deal="$deal" :talk="$talk" :id="$id.'-own'"/>@endif
@endif
