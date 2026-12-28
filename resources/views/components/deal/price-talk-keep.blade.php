{{-- «Оставить 2 270 000 ₽», «Отозвать …» (28.12.2026, `TalkPrice::keep`): новой цены не будет, сделка идёт как шла, без переспроса.
     Кнопка — слотом. --}}
@props(['deal', 'talk'])
<form method="post" action="{{ \App\Offers\PriceTalk::url($deal) }}" data-turbo-frame="_top" {{ $attributes }}>
    @csrf
    <input type="hidden" name="do" value="keep"><input type="hidden" name="talk" value="{{ $talk->id }}">
    {{ $slot }}
</form>
