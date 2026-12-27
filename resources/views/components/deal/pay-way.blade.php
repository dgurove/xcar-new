{{-- Способ оплаты строкой с меню, содержимое под ней меняется с выбором (27.12.2026, владелец: «дропдаун в строке, а не слайдер», «чтобы
     было понятно, что здесь оплата ТС таким-то способом, а здесь услуг подбора таким-то»). Одна на «Оплату ТС» и «Оплату услуг подбора»
     менеджера и на подбор в CRM. Выбор ничего не меняет в базе и не спрашивает. `ways` — способ => подпись, `way` — открытый, слоты
     `link`, `bill`, `cash` — что под каждым; способ один — просто значением, ни одного — только «Кому» (`to`, строкой над способом).
     `under` — между строками и содержимым способа (покупатель). --}}
@props(['id', 'ways', 'way' => null, 'label' => 'Способ оплаты', 'to' => null, 'under' => null, 'link' => null, 'bill' => null, 'cash' => null])
@php
    $panes = array_intersect_key(['link' => $link, 'bill' => $bill, 'cash' => $cash], $ways);
    $way = isset($panes[$way]) ? $way : array_key_first($panes);
    $icons = ['link' => 'card', 'bill' => 'document', 'cash' => 'cash'];
@endphp
@if ($way || $to)
<div data-controller="reveal" data-reveal-label-selector-value="#{{ $id }}-word" {{ $attributes->class('flex flex-col gap-3') }}>
    <div class="list">
        @if ($to)<div class="row"><span class="min-w-0 flex-1 text-ink-muted">Кому</span><span class="text-right">{{ $to }}</span></div>@endif
        @if (count($panes) > 1)
            <x-ui.more :id="$id" :label="$label">
                <x-slot:trigger>
                    <button type="button" class="row pay-way w-full text-left" data-action="sheet#open" aria-haspopup="dialog" aria-controls="{{ $id }}">
                        <span class="min-w-0 flex-1 text-ink-muted">{{ $label }}</span>
                        {{-- Меню растёт из значения, а не из середины строки (`sheet_controller`). --}}
                        <span class="flex items-center gap-2" data-pop-anchor><span id="{{ $id }}-word" class="text-right">{{ $ways[$way] }}</span><x-ui.icon name="unfold" class="size-4 shrink-0 text-ink-dim"/></span>
                    </button>
                </x-slot:trigger>
                @foreach (array_keys($panes) as $key)
                    <label class="menu-item"><input type="radio" class="menu-radio sr-only" name="{{ $id }}" value="{{ $key }}" @checked($key === $way) data-action="reveal#pick" data-reveal-label="{{ $ways[$key] }}"><x-ui.icon :name="$icons[$key]"/><span>{{ $ways[$key] }}</span></label>
                @endforeach
            </x-ui.more>
        @elseif ($way)
            <div class="row"><span class="min-w-0 flex-1 text-ink-muted">{{ $label }}</span><span class="text-right">{{ $ways[$way] }}</span></div>
        @endif
    </div>
    {{ $under }}
    @foreach (array_filter($panes) as $key => $pane)
        <div class="flex flex-col gap-3" data-reveal-target="pane" data-reveal-key="{{ $key }}" @if ($key !== $way) hidden @endif>{{ $pane }}</div>
    @endforeach
</div>
@endif
