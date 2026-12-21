@php
    $palette = ['lime' => '#97bf0d', 'orange' => '#ff8800', 'red' => '#ff3b30', 'blue' => '#2456b3', 'grey' => '#808080'];
@endphp
{{-- Метки: «+» в строке заголовка (18.12.2026, `x-ui.title-add`), ниже список, который переставляют за ручку; у строки «⋯» —
     «Изменить» (шторка метки) и «Удалить». 07.10.2026: поля строками (.fields), кнопка .sheet-foot. --}}
<x-ui.cabinet title="Метки">
    <x-slot:actions class="!w-auto ml-auto"><x-ui.title-add label="Новая метка" sheet="tag-new"/></x-slot:actions>
    <div>
        <div data-controller="sheet" data-action="tag-new:open@window->sheet#open" class="contents">
            <x-ui.sheet id="tag-new" title="Новая метка" tall>
                <form data-ready method="post" action="/settings/tags" class="flex flex-col gap-4">
                    @csrf
                    <div class="fields">
                        <x-ui.field name="name" label="Название" required maxlength="40"/>
                        <x-ui.field name="color" label="Цвет" :options="\App\Offers\Tag::COLORS" value="grey"/>
                    </div>
                    @include('admin.tags.vendors', ['picked' => []])
                    <x-ui.sheet-foot>Добавить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
    <div class="list" data-controller="order" data-order-url-value="/settings/tags/order">
        @foreach ($tags as $tag)
            <div class="row" data-id="{{ $tag->id }}">
                <span class="cursor-grab touch-none text-ink-muted" data-handle><x-ui.icon name="drag" class="size-5"/></span>
                <span class="size-3 shrink-0 rounded-full" style="background: {{ $palette[$tag->color] ?? $palette['grey'] }}"></span>
                <span class="min-w-0 flex-1 truncate">{{ $tag->name }}</span>
                {{-- Вендоры, чьим предложениям метка ставится сама, — логотипами. --}}
                @if ($tag->vendors->isNotEmpty())<span class="flex shrink-0 items-center gap-1" title="Ставится: {{ $tag->vendors->pluck('name')->implode(', ') }}">@foreach ($tag->vendors as $v)<x-vendor.logo :vendor="$v" class="size-5"/>@endforeach</span>@endif
                @if ($used[$tag->name] ?? 0)<a href="/offers?q={{ urlencode($tag->name) }}" class="chip nums font-normal">{{ $used[$tag->name] }}</a>@endif
                <x-ui.more :id="'tag-more-'.$tag->id" label="Действия с меткой" class="more-pill--bare">
                    <button type="button" class="menu-item w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="tag-{{ $tag->id }}:open"><x-ui.icon name="edit" class="size-5"/>Изменить</button>
                    <form method="post" action="/settings/tags/{{ $tag->id }}" class="contents" data-turbo-confirm="Удалить метку «{{ $tag->name }}»?{{ ($used[$tag->name] ?? 0) ? ' Она снимется с '.$used[$tag->name].' предложений.' : '' }}">
                        @csrf @method('delete')
                        <button type="submit" class="menu-item w-full text-danger" role="menuitem"><x-ui.icon name="delete" class="size-5"/>Удалить</button>
                    </form>
                </x-ui.more>
                <div class="contents" data-controller="sheet" data-action="tag-{{ $tag->id }}:open@window->sheet#open">
                <x-ui.sheet id="tag-{{ $tag->id }}" title="Метка" tall>
                    <form method="post" action="/settings/tags/{{ $tag->id }}" class="flex flex-col gap-4">
                        @csrf @method('put')
                        <div class="fields">
                            <x-ui.field name="name" label="Название" :value="$tag->name" required maxlength="40"/>
                            <x-ui.field name="color" label="Цвет" :options="\App\Offers\Tag::COLORS" :value="$tag->color"/>
                        </div>
                        @include('admin.tags.vendors', ['picked' => $tag->vendors->pluck('id')->all()])
                        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                    </form>
                    <form method="post" action="/settings/tags/{{ $tag->id }}" class="mt-2" data-turbo-confirm="Удалить метку «{{ $tag->name }}»?{{ ($used[$tag->name] ?? 0) ? ' Она снимется с '.$used[$tag->name].' предложений.' : '' }}">
                        @csrf @method('delete')
                        <x-ui.button block variant="danger">Удалить</x-ui.button>
                    </form>
                </x-ui.sheet>
                </div>
            </div>
        @endforeach
    </div>
    </div>
</x-ui.cabinet>
