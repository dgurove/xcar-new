{{-- Наценка условия B2B (01.12.2026, владелец выбрал макет А; затем: «не дропдауном, а просто в окне», «шкалы не хватает — для
     наглядности, не кликабельной»): сверху шкала только для показа, ниже диапазоны строками, выбранная — правкой отдельной
     карточкой под списком. Рисует `rules_rows_controller`, в форму — скрытое `name` JSON [[до, ₽, %], …], сервер приводит
     `Pricing::clean`. --}}
@props(['rules', 'name' => 'floor_rules', 'label' => 'Наценка к оценочной'])
<div class="flex flex-col gap-2" data-controller="rules-rows" data-rules-rows-rules-value='@json($rules)'>
    <span class="px-1 text-sm text-ink-muted">{{ $label }}</span>
    <input type="hidden" name="{{ $name }}" value='@json($rules)' data-rules-rows-target="input">
    <div class="floor-scale-track" aria-hidden="true">
        <div class="floor-scale-bar rules-scale" data-rules-rows-target="bar"></div>
        <div class="floor-scale-edges nums" data-rules-rows-target="edges"></div>
    </div>
    <div class="list">
        <div class="contents" data-rules-rows-target="list"></div>
        <button type="button" class="row text-left text-accent-text" data-action="rules-rows#add">+ Диапазон</button>
    </div>
    <div class="rules-edit" data-rules-rows-target="edit" hidden></div>
</div>
