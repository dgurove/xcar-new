{{-- Кнопка «Приложить…» — одна на всё приложение и одного вида: белая, 36, во всю ширину своего места, скрепка и слова, что приложить
     (27.12.2026, владелец: «кнопки „Приложить“ по-разному выглядят, это неправильно, должно быть единство стилей»). Переключателей вида
     нет: лаймовая — кнопка, что меняет дело («Отдал наличными», «Беру в работу»), а эта открывает выбор файла. Поле выбора — слотом;
     своими классами её не рисуют (`blade-lint`). Документ сделки одним файлом — `x-ui.photo-pdf`, он ставит эту же кнопку. --}}
@props(['label', 'disabled' => false])
@php $look = 'btn btn-s btn-quiet relative w-full gap-2 '.($disabled ? 'opacity-50' : 'cursor-pointer'); @endphp
@if ($disabled)
    <button type="button" class="{{ $look }}" disabled><x-ui.icon name="attach" class="size-4"/>{{ $label }}</button>
@else
    <label class="{{ $look }}"><x-ui.icon name="attach" class="size-4"/>{{ $label }}{{ $slot }}</label>
@endif
