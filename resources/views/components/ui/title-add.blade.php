{{-- «+» в строке заголовка экрана-списка — одна дверь (18.12.2026, владелец по «Меткам»: строка «+ Новая метка» лаймовым кружком —
     «мы так уже не делаем, как по гайдлайнам Apple правильнее»): лаймовый кружок, как «+» в навигации iOS и «Новый» у «Предложений».
     Ставят в слот `actions` у `x-ui.cabinet` / `x-ui.shell`. href — переход; иначе sheet — id шторки, она слушает `{sheet}:open`
     (`data-action="{sheet}:open@window->sheet#open"` у её контроллера). Внутри блоков и шторок добавление — строкой
     `x-ui.row-icon tone="accent"` с лаймовой подписью. --}}
@props(['label', 'href' => null, 'sheet' => null])
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class('btn btn-s btn-accent btn-round title-add shrink-0') }} aria-label="{{ $label }}" title="{{ $label }}"><x-ui.icon name="add" class="size-5"/></a>
@else
    <button type="button" {{ $attributes->class('btn btn-s btn-accent btn-round title-add shrink-0') }} data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $sheet }}:open" aria-label="{{ $label }}" title="{{ $label }}"><x-ui.icon name="add" class="size-5"/></button>
@endif
