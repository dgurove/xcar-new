{{-- «Скачать» у документа — одна дверь (27.12.2026, владелец: «кнопку скачать я бы нормальную сделал»; был бледный значок без кнопки):
     белый кружок 36, как остальные кнопки. С `href` — ссылка на файл (`file` — имя скачанного), без него — кнопка со своим действием. --}}
@props(['href' => null, 'file' => null])
@php $attributes = $attributes->merge(['class' => 'btn btn-s btn-quiet btn-round', 'aria-label' => 'Скачать', 'title' => 'Скачать']); @endphp
@if ($href)
    <a href="{{ $href }}" download data-controller="file" data-action="file#share" @if ($file) data-file-name="{{ $file }}" @endif {{ $attributes }}><x-ui.icon name="download"/></a>
@else
    <button type="button" {{ $attributes }}><x-ui.icon name="download"/></button>
@endif
