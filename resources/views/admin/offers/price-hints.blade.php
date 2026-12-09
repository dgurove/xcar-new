{{-- Подсказки новой цены продажи от прежней (`ReturnToSale::hints`): «−5 %», «−10 %», «−50 000», «Как было». Чип вписывает сумму
     в поле `name` ближайшего `data-put-scope` (без `name` — в первое поле), как будто её набрали. --}}
@php($hints = \App\Offers\Actions\ReturnToSale::hints((int) $asking))
@if ($hints)
    <div class="sheet-chips">
        @foreach ($hints as $label => $value)
            <button type="button" class="chip nums" data-controller="put" data-action="put#set" data-put-value-param="{{ \App\Support\Money::nums($value) }}" data-put-keep-param="true" @isset($name) data-put-name-param="{{ $name }}" @endisset>{{ $label }}</button>
        @endforeach
    </div>
@endif
