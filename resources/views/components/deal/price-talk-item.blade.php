{{-- Пункт «⋯» шапки чата и блока «Продажа» (28.12.2026, владелец: цена — дело сделки, а не сообщения): «Новая цена сделки…» — шторкой
     `{id}`; цену уже обсуждают — «Отозвать …» или «Оставить …» (`PriceTalk::keepWord`). Кому показать, решает вызывающий. --}}
@props(['deal', 'talk' => null, 'id'])
@if ($talk)
    <x-deal.price-talk-keep :deal="$deal" :talk="$talk">
        <button class="menu-item w-full" role="menuitem"><x-ui.icon name="undo" class="size-5"/>{{ $talk->keepWord() }}</button>
    </x-deal.price-talk-keep>
@else
    <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="{{ $id }}:open"><x-ui.icon name="price" class="size-5"/>Новая цена сделки…</button>
@endif
