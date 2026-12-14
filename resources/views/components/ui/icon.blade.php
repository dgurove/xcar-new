{{-- Значок по смыслу — одна дверь (`App\Support\Icon`, 14.12.2026): name — смысл («logistics», «close»), не рисунок; рисунок
     меняют только в словаре. На странице — ссылка на символ спрайта `/icons.svg`, в письмах и PDF — путь внутри. fill — залитый
     вариант (если он есть у смысла: выбранное, срочное), bold — жирный. Свой размер в классах (size-4, w-5) важнее size-6 по
     умолчанию: в собранном CSS size-6 идёт позже и иначе побеждал бы. --}}
@props(['name', 'fill' => false, 'bold' => false])
@php $class = trim((string) $attributes->get('class', '')); @endphp
{!! \App\Support\Icons::svg($name, $fill ? 'fill' : ($bold ? 'bold' : ''), trim((preg_match('/\b(size|w|h)-/', $class) ? '' : 'size-6 ').$class), $attributes->except('class')->toHtml()) !!}
