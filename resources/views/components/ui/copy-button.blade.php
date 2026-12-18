{{-- Кнопка «Скопировать» внутри поля — одна дверь (18.12.2026, владелец выбрал «Б, кружок» по макету
     `notes/mockups/copy-button-2026-12-18.html`; до того лаймовый квадрат, приклеенный к краю поля, — «устаревше»): белый кружок
     32 по двери `surface-control`, значок цветом текста; скопировалось — лаймовый круг с галкой на 1,5 с (`copy_controller`,
     `is-copied`). Стоит в `.copy-box` вместе с полем (цель `field` того же `copy`) или текстом; corner — в правый верхний угол
     блока текста; action — своё действие вместо `copy#copy` (текст «Поделиться» — `share#copy`). У пустого поля кнопки нет (`copy#sync`). --}}
@props(['corner' => false, 'label' => 'Скопировать', 'action' => 'copy#copy'])
<button type="button" {{ $attributes->class(['copy-btn surface-control', 'copy-btn--corner' => $corner]) }} data-copy-target="button" data-action="{{ $action }}" aria-label="{{ $label }}" title="{{ $label }}"><x-ui.icon name="copy" class="copy-ico size-4"/><x-ui.icon name="done" bold class="copy-ok size-4"/></button>
