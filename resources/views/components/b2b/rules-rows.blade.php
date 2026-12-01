{{-- Наценка условия B2B списком (01.12.2026, владелец выбрал макет А): строка — диапазон и наценка текстом, нажатие — правка
     строки под ней, ниже «+ Диапазон». Рисует `rules_rows_controller`, в форму — скрытое `name` JSON [[до, ₽, %], …], сервер
     приводит `Pricing::clean`. --}}
@props(['rules', 'name' => 'floor_rules', 'label' => 'Наценка к оценочной'])
<div class="flex flex-col gap-1.5" data-controller="rules-rows" data-rules-rows-rules-value='@json($rules)'>
    <span class="px-1 text-sm text-ink-muted">{{ $label }}</span>
    <input type="hidden" name="{{ $name }}" value='@json($rules)' data-rules-rows-target="input">
    <div class="list">
        <div class="contents" data-rules-rows-target="list"></div>
        <button type="button" class="row w-full text-left text-accent-text" data-action="rules-rows#add">+ Диапазон</button>
    </div>
</div>
