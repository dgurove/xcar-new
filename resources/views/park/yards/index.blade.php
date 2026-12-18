{{-- Площадки в три вида: плитка — название, адрес, чип свободных и схема (нажатие — схема во весь экран); строка — то же
     без схемы (нажатие — шторка со схемой и формой); таблица — столбцы и карточка строки. Чип занятых мест ведёт к ТС. Цифр-итогов нет. --}}
@php use App\Support\ListView; $admin = auth()->user()->isParkAdmin(); $editsPlan = auth()->user()->editsYardPlan(); $view = ListView::pick(request(), $yards->count()) ?? ListView::GRID; $free = fn ($y) => $y->capacity ? max(0, $y->capacity - $y->stored_vehicles_count) : null; @endphp
<x-ui.shell title="Парковки" :count="$yards->count()" :detail="$detail">
    <x-ui.toolbar :sort="$sort" :pills="['open' => 'Открытые', 'all' => 'Все']" :pill="$closed ? 'all' : 'open'" pill-param="closed" :counts="['all' => $closedCount ?: null]" name="yards">
        <x-slot:extra><x-ui.view-switch :current="$view"/></x-slot:extra>
        <x-slot:actions>
            {{-- Заводит и правит парковки только админ: управляющему это настройки. --}}
            @if ($admin)
            <span data-controller="sheet" class="contents">
                <button type="button" class="btn btn-s btn-accent shrink-0 rounded-full" data-action="sheet#open"><x-ui.icon name="add" class="size-4"/><span class="hidden sm:inline">Парковка</span></button>
                <x-ui.sheet id="yard-new" title="Новая парковка">@include('park.yards.form', ['yard' => null])</x-ui.sheet>
            </span>
            @endif
        </x-slot:actions>
    </x-ui.toolbar>
    @if ($yards->isEmpty())
        <x-ui.empty class="mt-6">Парковок нет</x-ui.empty>
    @elseif (ListView::isTable($view))
        <x-ui.table id="yards" class="mt-6" :view="$view">
            <x-slot:head><tr><x-ui.th :sort="$sort" key="name" class="grow">Парковка</x-ui.th><th class="cell-dim hidden sm:table-cell">Город</th><th class="num hidden sm:table-cell">Мест</th><x-ui.th :sort="$sort" key="stored" class="num">Занято</x-ui.th><x-ui.th :sort="$sort" key="free" class="num">Свободно</x-ui.th></tr></x-slot:head>
            @foreach ($yards as $yard)
                <tr data-detail-key="{{ $yard->id }}" id="yard-{{ $yard->id }}" class="{{ $yard->is_active ? '' : 'text-ink-muted' }}">
                    <td class="grow">
                        <x-ui.row-link :key="$yard->id"><span class="cell-title">{{ $yard->name }}</span></x-ui.row-link>
                        <span class="cell-sub">@unless ($yard->is_active)<span>закрыта</span>@endunless<span class="sm:hidden">{{ trim(($yard->settlement?->title() ?? '').', '.($yard->address ?? ''), ', ') }}</span></span>
                    </td>
                    <td class="cell-dim hidden sm:table-cell">{{ trim(($yard->settlement?->title() ?? '').', '.($yard->address ?? ''), ', ') }}</td>
                    <td class="num nums hidden sm:table-cell">{{ $yard->capacity ?: '' }}</td>
                    <td class="num nums">{{ $yard->stored_vehicles_count }}</td>
                    <td class="num nums {{ $free($yard) === 0 ? 'text-danger' : '' }}">{{ $free($yard) ?? '' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @elseif ($view === ListView::LIST)
        <div class="list mt-6">
            @foreach ($yards as $yard)
                <div data-controller="sheet">
                    <x-ui.sheet-row>
                        <div class="min-w-0 flex-1">
                            <div class="truncate">{{ $yard->name }}</div>
                            <div class="row-sub">@unless ($yard->is_active)<span class="text-ink">закрыта</span>@endunless<span>{{ trim(($yard->settlement?->title() ?? '').', '.($yard->address ?? ''), ', ') }}</span>@if ($yard->capacity)<span class="nums {{ $free($yard) === 0 ? 'text-danger' : '' }}">{{ $free($yard) }} свободно</span>@endif</div>
                        </div>
                        <span class="nums shrink-0 text-ink-muted">{{ $yard->stored_vehicles_count }}</span>
                        <x-ui.chevron/>
                    </x-ui.sheet-row>
                    <x-ui.sheet id="yard-{{ $yard->id }}" :title="$yard->name" wide>
                        @if ($yard->rows)<a href="/yards/{{ $yard->id }}/plan" class="plan-tile-link mb-4" aria-label="Схема"><x-park.yard-plan :yard="$yard" :cars="$yard->storedVehicles->whereNotNull('spot')->keyBy('spot')" mode="tile"/></a>@endif
                        @if (! $yard->rows && $editsPlan)<a href="/yards/{{ $yard->id }}/plan/edit" class="btn btn-quiet mb-4 w-full">Нарисовать схему</a>@endif
                        @if ($admin)@include('park.yards.form', ['yard' => $yard])@endif
                    </x-ui.sheet>
                </div>
            @endforeach
        </div>
    @else
        <div class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($yards as $yard)
                {{-- Шторка правки — только админу: без неё у управляющего контроллер шторки искал свой <dialog> и падал. --}}
                <div class="box flex min-w-0 flex-col gap-3" @if ($admin) data-controller="sheet" data-action="yard-{{ $yard->id }}:open@window->sheet#open" @endif>
                    <div class="flex items-start gap-2">
                        <div class="min-w-0 flex-1">
                            <div>{{ $yard->name }}@unless ($yard->is_active) <x-ui.state tone="closed">закрыта</x-ui.state>@endunless</div>
                            {{-- Адрес и свободные места — фразой, места — ссылкой в «Наличие» этой парковки. --}}
                            <div class="detail-line !mt-1 text-sm">
                                @if ($yard->settlement || $yard->address)<x-ui.place>{{ trim(($yard->settlement?->title() ?? '').', '.($yard->address ?? ''), ', ') }}</x-ui.place>@endif
                                @if ($yard->capacity)<a href="/cars?yard={{ $yard->id }}" class="nums {{ $free($yard) === 0 ? 'text-danger' : 'text-accent-text' }}">{{ $free($yard) }} свободно</a>@else<a href="/cars?yard={{ $yard->id }}" class="nums text-accent-text">{{ $yard->stored_vehicles_count }} ТС</a>@endif
                            </div>
                        </div>
                        @if ($admin)<x-ui.more :id="'yard-more-'.$yard->id" label="Действия с парковкой" class="more-pill--bare"><button type="button" class="menu-item w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="yard-{{ $yard->id }}:open"><x-ui.icon name="edit" class="size-5"/>Изменить</button></x-ui.more>@endif
                    </div>
                    @if ($yard->rows)
                        <a href="/yards/{{ $yard->id }}/plan" class="plan-tile-link" aria-label="Схема «{{ $yard->name }}»"><x-park.yard-plan :yard="$yard" :cars="$yard->storedVehicles->whereNotNull('spot')->keyBy('spot')" mode="tile"/></a>
                    @elseif ($editsPlan)
                        <a href="/yards/{{ $yard->id }}/plan/edit" class="btn btn-s btn-quiet self-start rounded-full"><x-ui.icon name="add" class="size-4"/>Схема</a>
                    @endif
                    @if ($admin)<x-ui.sheet id="yard-{{ $yard->id }}" title="Парковка">@include('park.yards.form', ['yard' => $yard])</x-ui.sheet>@endif
                </div>
            @endforeach
        </div>
    @endif
</x-ui.shell>
