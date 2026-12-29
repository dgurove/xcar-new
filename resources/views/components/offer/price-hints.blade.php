{{-- Ряд готовых цен под полем суммы, один на все окна (29.12.2026, владелец: «может переиспользовать существующие блоки назначения цен,
     вместо того чтобы опять велосипед изобретать»): «Цены» ТС, «Без подтверждений», «Изменить подтверждение», «Новая цена сделки»,
     «Отдаём за» в гараж. `hints` — подпись => сумма, нажатие вписывает её в поле `field` ближайшего `data-put-scope`, как будто набрали.
     Имя поля называют всегда: без него чип попадал в первое поле формы, а у «Изменить подтверждение» это сегмент «Для покупателя | В гараж». --}}
@props(['hints', 'field'])
@if ($hints)
    <div {{ $attributes->class('sheet-chips') }}>
        @foreach ($hints as $label => $value)
            <button type="button" class="chip nums" data-controller="put" data-action="put#set" data-put-value-param="{{ \App\Support\Money::nums($value) }}" data-put-name-param="{{ $field }}" data-put-keep-param="true">{{ $label }}</button>
        @endforeach
    </div>
@endif
