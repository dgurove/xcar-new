{{-- «Скачать» у документа — одна дверь: обычная кнопка со значком и словом (27.12.2026, владелец: «в любом нормальном приложении сделали бы
     нормальную кнопку „Скачать“ с иконкой»; бледный значок и белый кружок без слова отвергнуты). С `href` — ссылка на файл (`file` — имя
     скачанного), без него — кнопка со своим действием. --}}
@props(['href' => null, 'file' => null])
@php $attributes = $attributes->merge(['class' => 'btn btn-s btn-quiet shrink-0']); @endphp
@if ($href)
    <a href="{{ $href }}" download data-controller="file" data-action="file#share" @if ($file) data-file-name="{{ $file }}" @endif {{ $attributes }}><x-ui.icon name="download"/>Скачать</a>
@else
    <button type="button" {{ $attributes }}><x-ui.icon name="download"/>Скачать</button>
@endif
