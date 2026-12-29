{{-- Подсказки новой цены продажи от прежней (`ReturnToSale::hints`): «−5 %», «−10 %», «−50 000», «Как было», ниже закупочной `floor` — нет.
     Чип вписывает сумму в поле «Цена продажи» ближайшего `data-put-scope`, как будто её набрали. Имя поля — здесь, а не переменной `name`:
     `@include` видит переменные страницы, и на странице ТС чипы искали поле «Прямая сделка» и молчали (29.12.2026). --}}
@php($hints = \App\Offers\Actions\ReturnToSale::hints((int) $asking, (int) $floor))
@if ($hints)
    <div class="sheet-chips">
        @foreach ($hints as $label => $value)
            <button type="button" class="chip nums" data-controller="put" data-action="put#set" data-put-value-param="{{ \App\Support\Money::nums($value) }}" data-put-name-param="asking_price" data-put-keep-param="true">{{ $label }}</button>
        @endforeach
    </div>
@endif
