{{-- Строка «Вывоза» (18.10.2026, Катя и Лиза: «не хватает номера убытка, логотипа страховой, менеджера — кому везти»).
     Столбцы — `TransportController::table` (шапка `x-table.head` по тому же описанию). Ведущим
     логистику — где продажа (`SaleState`): ищем покупателя меньше трёх суток — строка приглушена, три и больше — слово красным, строка в полный цвет;
     покупатель есть — словом цветом и менеджер чипом «кому везти». Второй этаж названия (телефон, карточка
     рядом — краткая таблица показывает только `sm:hidden`): номер убытка с логотипом, продажа или что дальше, «→ Иван П.»,
     кто вывозит. checkable — столбец галочек пачки на «Без исполнителя» (в выдаче лупы галочка — только у задачи без
     исполнителя). preset — вкладка в ссылке строки: карточке не нужно вычислять её заново. table — столбцы
     (`TransportController::table`), ячейки — в его порядке. --}}
@props(['t', 'table', 'preset' => null, 'peek' => null])
@php
    $me = auth()->user();
    $lead = $me->leadsLogistics();
    $staff = $me->isStaff();
    $has = fn (string $k) => $table->has($k);
    $checkable = $table->has('pick');
    $sale = $lead ? \App\Logistics\SaleState::of($t) : null;
    $deciding = $t->state === \App\Logistics\TransportState::New;
    // Шаг вне своего столбца — только когда он не тот же, что у всей вкладки («выбрать исполнителя», «у логиста»): в выдаче лупы.
    $stepHere = $has('step') || ! in_array($t->state, [\App\Logistics\TransportState::New, \App\Logistics\TransportState::Logist], true);
    // Пустой второй строки не бывает: шаг пишется, когда «куда» нет.
    // Себя исполнитель в строке не видит; у логиста без исполнителя — «у логиста».
    $who = $t->isExecutedBy($me) ? null : $t->executor;
    $logist = ! $t->executor && $t->logist && $t->logist_id !== $me->id ? $t->logist : null;
    $late = $t->isLate();
    $manager = $sale?->manager;
    // Строка — маршрут (20.10.2026, `Logistics\Route`): ключ — `route_id`, «куда» — цель маршрута (последний отрезок),
    // межрегион — если он у любого отрезка (столбец «Кому везти» на ПК), «дальше без исполнителя» — точкой у названия.
    $legs = $t->relationLoaded('routeLegs') ? $t->routeLegs : collect([$t]);
    $goal = $legs->count() > 1 ? $legs->last() : $t;
    // Ключ строки: маршрут; во вкладках «Вывоза» CRM (`peek`) — номер машины, строка открывает её окно. Не `$key`: им перебирают
    // столбцы ниже, и ссылка названия вела на `?peek=title` (до 24.11.2026 нажатие по названию в логистике ничего не открывало).
    $rowKey = $peek ?? ($t->route_id ?? $t->id);
    // Цель другого отрезка — без его продажи (она та же, что у строки): к менеджеру — по продаже строки.
    $goalLabel = $goal === $t ? $t->routeLabel() : match ($goal->destination) {
        \App\Logistics\Point::Keeper => \App\Logistics\Transport::keeperLabel($t->saleOffer()) ?? \App\Logistics\Point::Keeper->label(),
        null => $goal->to_address,
        default => $goal->destinationLabel(),
    };
    // Куда — одной фразой задачи (`routeLabel`); менеджер чипом, когда точка — к нему (или не выбрана у старой задачи).
    $to = $manager && in_array($goal->destination, [null, \App\Logistics\Point::Keeper], true) && $goal->reach === null ? null : $goalLabel;
    $manager = $to ? null : $manager;
    $far = $legs->contains(fn ($l) => $l->reach === \App\Logistics\Reach::Intercity);
    $ahead = ($lead || $t->hasLogist($me)) && $legs->contains(fn ($l) => $l->seq > $t->seq && $l->state === \App\Logistics\TransportState::Planned && ! $l->executor_id);
    $ref = $t->car?->claim_ref;
    $vendorId = $t->vendorId();
    // Срок обязывающего предложения (19.10.2026): горит без покупателя — меткой у названия, строка в полный цвет.
    $binding = $has('binding') && $t->forSale() ? $t->offer : null;
    // Поставщик написал о вывозе (01.12.2026, `PickupMail`) — дело наше: «ответить поставщику» зелёным вместо шага.
    $wrote = $lead && $t->supplierWrote();
    $nextWord = match (true) { $wrote => 'ответить поставщику', $late => 'не вывезли в срок', default => $t->next() };
    $nextTone = match (true) { $wrote => 'text-accent-text', $late => 'text-danger', default => $t->state->tone() };
@endphp
<tr data-detail-key="{{ $rowKey }}" id="transport-{{ $rowKey }}" data-search-row @class(['is-dim' => $sale?->waiting && ! ($binding && \App\Offers\Binding::panics($binding))])>
    @foreach ($table->columns as $key => $col)
        @switch($key)
        @case('pick')
    <td class="{{ $col->classes() }}">@if ($deciding)<label class="row-check" aria-label="Выбрать"><span class="check"><input type="checkbox" id="pick-transport-{{ $t->id }}" data-turbo-permanent name="transports[]" value="{{ $t->id }}" data-pick-target="box" data-action="pick#sync"></span></label>@endif</td>
        @break
        @case('title')
    <td class="{{ $col->classes() }}">
        <x-ui.row-link :key="$rowKey" :with="$preset ? ['preset' => $preset] : []"><span class="cell-title"><x-ui.cat-icon :category="$t->category()"/><span class="cell-name">{{ $t->title() }}</span><x-car.keys :count="$t->car?->keys_count"/><x-ui.links :transport="$t"/>@if ($ahead)<span class="row-signal" title="Дальше без исполнителя" aria-label="Дальше без исполнителя"><span class="size-2 rounded-full bg-urgent"></span></span>@endif @if ($binding)<x-offer.binding :offer="$binding" icon class="sm:hidden"/>@endif{{ "" }}@if ($has('created'))<span class="line-end sm:hidden">{{ \App\Support\Ago::html($t->created_at, time: true) }}</span>@endif</span></x-ui.row-link>
        {{-- Вторая строка — одна линия (20.10.2026, владелец: «строки — чтобы быстро найти, а не печатать всю информацию»): что
             дальше цветным словом целиком и куда — режется «…». Номер убытка, путь через стоянки, кто вывозит — в карточке и
             столбцах ПК, межрегион — чипом-фильтром и в карточке; «дальше без исполнителя» — оранжевой точкой у названия. --}}
        <span class="cell-sub cell-sub--one">
            @if ($wrote)<span @class(['shrink-0', 'sm:hidden' => $has('step') || $has('letter'), $nextTone])>{{ $nextWord }}</span>@if ($has('letter') && $t->supplierLetter)<span class="sm:hidden min-w-0 truncate text-ink-muted">{{ \App\Offers\InsurerReplies::words($t->supplierLetter) }}</span>@endif
            @elseif ($sale && $deciding)<span class="sm:hidden shrink-0 {{ $sale->tone }}" @if ($sale->hint) title="{{ $sale->hint }}" @endif>{{ $sale->word }}</span>
            @elseif ($stepHere || (! $manager && ! $to))<span @class(['shrink-0', 'sm:hidden' => $has('step') || $preset === 'early', $nextTone])>{{ $nextWord }}</span>@endif
            @if ($manager)<span class="sm:hidden min-w-0 truncate">→ {{ $manager->shortName() }}</span>@elseif ($to)<span class="sm:hidden min-w-0 truncate">→ {{ $to }}</span>@endif
        </span>
    </td>
        @break
        @case('client')
    <td class="{{ $col->classes() }}"><span @class(['text-ink-muted' => ! $t->client])>{{ $t->client?->name ?? 'XCAR' }}</span></td>
        @break
        @case('vendor')
    <td class="{{ $col->classes() }}"><x-vendor.ref :vendor-id="$vendorId" :ref="$ref" cell/></td>
        @break
        @case('sale')
    <td class="{{ $col->classes() }}"><span class="{{ $sale?->tone }}" @if ($sale?->hint) title="{{ $sale->hint }}" @endif>{{ $sale?->word }}</span></td>
        @break
        @case('binding')
    <td class="{{ $col->classes() }} {{ $binding && \App\Offers\Binding::panics($binding) ? 'text-danger' : 'text-ink-muted' }}">{{ $binding?->binding_until ? \App\Offers\Binding::html($binding->binding_until) : '' }}</td>
        @break
        @case('to')
    <td class="{{ $col->classes() }}">@if ($manager)<x-ui.person :user="$manager"/>@elseif ($to)<span class="text-ink-muted">{{ $to }}</span>@endif @if ($far)<span class="block text-sm text-ink-muted">между регионами</span>@endif</td>
        @break
        @case('city')
    <td class="{{ $col->classes() }}">@if ($city = $t->city())<x-ui.place class="whitespace-nowrap text-ink-muted">{{ $city }}</x-ui.place>@endif</td>
        @break
        @case('step')
    <td class="{{ $col->classes() }}"><span class="{{ $nextTone }}">{{ $nextWord }}</span></td>
        @break
        @case('letter')
    <td class="{{ $col->classes() }}">@if ($wrote && $t->supplierLetter)<span class="block truncate" title="{{ \App\Offers\InsurerReplies::words($t->supplierLetter) }}">{{ \App\Offers\InsurerReplies::words($t->supplierLetter) ?: 'письмо без текста' }}</span>@endif</td>
        @break
        @case('who')
    <td class="{{ $col->classes() }}">@if ($who)<x-ui.person :user="$who"/>@elseif ($logist)<span class="text-ink-muted">у логиста {{ $logist->shortName() }}</span>@endif</td>
        @break
        @case('created')
    {{-- Телефон: дата — концом строки названия, а не столбцом (15.11.2026): вторая строка («→ Иван Петров») — во всю ширину. --}}
    <td class="{{ $col->classes() }} phone-off">{{ \App\Support\Ago::html($t->created_at, time: true) }}</td>
        @break
        @case('when')
    <td class="{{ $col->classes() }} {{ $late ? '!text-danger' : '' }}">{{ $t->shownLabel() }}</td>
        @break
        @endswitch
    @endforeach
</tr>
