{{-- «Скачать» — одна дверь: лаймовая кнопка со стрелкой вниз и словом (27.12.2026, владелец: «кнопку „Скачать“ обычно акцентной делают,
     а не белой»; кружок без слова и стрелка в квадратике, похожая на «Поделиться», отвергнуты). С `href` — ссылка на файл (`file` — имя
     скачанного), без него — кнопка со своим действием. --}}
@props(['href' => null, 'file' => null, 'label' => 'Скачать'])
@php $attributes = $attributes->merge(['class' => 'btn btn-s btn-accent shrink-0 gap-1.5']); @endphp
@if ($href)
    <a href="{{ $href }}" download data-controller="file" data-action="file#share" @if ($file) data-file-name="{{ $file }}" @endif {{ $attributes }}><x-ui.icon name="download" class="size-4"/>{{ $label }}</a>
@else
    <button type="button" {{ $attributes }}><x-ui.icon name="download" class="size-4"/>{{ $label }}</button>
@endif
