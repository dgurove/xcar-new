{{-- «Рекомендуем»: синий кружок с белой галочкой сразу после названия машины; с label — тег с подписью
     (страница предложения, карточка). Рисуется только у $offer->recommended — проверяет вызывающий. --}}
@props(['label' => false])
@if ($label)
<span {{ $attributes->merge(['class' => 'tag tag-recommended']) }}>
    <x-ui.icon name="recommended" class="mr-1 size-4 text-recommended"/>Рекомендуем
</span>
@else
<span {{ $attributes->merge(['class' => 'recommended']) }} role="img" aria-label="Рекомендуем" title="Рекомендуем"><x-ui.icon name="recommended" class="h-auto text-recommended"/></span>
@endif
