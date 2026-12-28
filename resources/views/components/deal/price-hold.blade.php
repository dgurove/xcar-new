{{-- Новая цена согласована, а вознаграждение и подбор не поделены (28.12.2026, `PriceTalk::settling`): на месте «Отправить» счёта, ссылки
     и договора — та же шторка, что у строки «Новая цена» в «Продаже» (`x-deal.price-talk-row`); модератору — чего ждём. --}}
@props(['deal', 'pill' => false])
@php($talk = \App\Offers\PriceTalk::liveFor($deal))
@if ($talk && auth()->user()?->canManageCrm() && $talk->acceptable())
    <button type="button" {{ $attributes->class(['btn btn-accent', 'btn-xs ml-1' => $pill, 'btn-s w-full' => ! $pill]) }} data-controller="emit" data-action="emit#send" data-emit-event-param="price-sale-{{ $talk->id }}-{{ $talk->state }}-final:open">{{ $pill ? 'Поделить' : 'Вознаграждение и подбор…' }}</button>
@else
    <span class="text-sm text-ink-muted">Ждём вознаграждение и подбор</span>
@endif
