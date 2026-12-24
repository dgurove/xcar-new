{{-- Предложения CRM — вкладки по шагам (владелец 04.10.2026): «Без закупочной цены» (модератор), «Без продажной цены»
     (админ; 05.10.2026 «Без цены» разделена надвое) — строки и карточка, к следующей по делу, «Оцененные» (галочки и
     «Выставить в продажу»), «Публикация» (группы по слотам, раньше — выше), «Опубликованные» (группы: выбрать, идёт приём, без подтверждений), «Архив». Галочки — pick_controller,
     форма `offers-pick` вне таблицы: строки к ней приписаны атрибутом form. --}}
@php
    use App\Http\Admin\OfferController;
    use App\Offers\Slots;
    $table = \App\Support\ListView::isTable($view);
    $admin = auth()->user()->canManageCrm();
    // Группы: «Публикация» — по слоту, «Опубликованные» и «Есть подтверждения» у админа — по тому, что делать. Остальное
    // одной группой.
    // «Есть подтверждения» по последнему подтверждению — одним списком, свежие сверху (`OfferController::flat`, 21.12.2026).
    $flatList = OfferController::flat($preset, $sort ?? null);
    $groups = match (true) {
        // «Плитками» (15.10.2026, начальник) — одна сетка без подписей пачек.
        $searching, $flatList, $view === \App\Support\ListView::GRID => collect(['' => $offers->getCollection()]),
        // «Из таблицы Кати»: заведённые черновики, под ними незаведённые номера ($ghosts) своей группой.
        $preset === 'legacy' => collect(['legacy' => $offers->getCollection()])->filter(fn ($list) => $list->isNotEmpty()),
        $preset === 'slots' => $offers->getCollection()->groupBy(fn ($o) => $o->slot_at->format('YmdHi')),
        // «Все» — группами по вкладкам в порядке колеса (16.11.2026, `OfferTabs`): строки уже в этом порядке.
        \App\Http\Admin\OfferController::summary($preset) !== null => $offers->getCollection()->groupBy(fn ($o) => 'tab:'.\App\Offers\OfferTabs::of($o)),
        // «Предложения из закупок» — подгруппами по вкладке, где машина Каркаде стояла бы (24.11.2026).
        $preset === \App\Http\Admin\OfferController::CARCADE_TAB => $offers->getCollection()->groupBy(fn ($o) => 'tab:'.(\App\Offers\OfferTabs::carcade()[$o->id] ?? \App\Offers\OfferTabs::OTHER)),
        // «Согласились на нашу цену» (5) и «Поставщик ответил» (3, интерес без сделки) — первыми, как в порядке запроса (`OfferController::PICK_ORDER`).
        $preset === 'bids' && $admin => $offers->getCollection()->groupBy(fn ($o) => OfferController::pickGroup($o))->sortBy(fn ($list, $key) => [5 => -2, 3 => -1][$key] ?? $key),
        $preset === 'estimating' => $offers->getCollection()->groupBy(fn ($o) => 'est'.OfferController::estimateGroup($o))->sortKeys(),
        // На парковке — первыми; группы с подписью, только когда такие есть (`OfferController::PARK_GROUPS`).
        in_array($preset, OfferController::PARK_TABS, true) && $admin && $offers->getCollection()->contains(fn ($o) => OfferController::parkGroup($o) < 2)
            => $offers->getCollection()->groupBy(fn ($o) => 'park'.OfferController::parkGroup($o))->sortKeys(),
        // «Отказ от сделки»: ждущие новую цену продажи — первыми (`OfferController::REFUSED_GROUPS`, 20.12.2026), только когда такие есть.
        $preset === 'refused' && $admin && $offers->getCollection()->contains(fn ($o) => $o->new_price_at)
            => $offers->getCollection()->groupBy(fn ($o) => 'np'.($o->new_price_at ? 0 : 1))->sortKeys(),
        default => collect(['' => $offers->getCollection()]),
    };
    // «Срок обязывающего сгорел» и «Горит срок обязывающего» — первыми группами над группами вкладки (`OfferController::HOT`,
    // 06.11.2026; две группы — 12.11.2026, `binding_soon`: 2 — сгорел, 1 — горит): строки уже первыми по порядку запроса;
    // остальные — в своих группах, у вкладки без групп — «Остальные». Есть ли такие — по числам групп всего списка (порция
    // их может не иметь) или по самим строкам.
    $hotTab = ! $searching && ! $flatList && $view !== \App\Support\ListView::GRID && in_array($preset, OfferController::HOT, true);
    if ($hotTab && (($groupCounts['burnt'] ?? 0) + ($groupCounts['hot'] ?? 0) > 0 || $offers->getCollection()->contains(fn ($o) => $o->binding_soon))) {
        $split = collect();
        foreach (['burnt' => 2, 'hot' => 1] as $key => $level) {
            $rows = $groups->flatten(1)->filter(fn ($o) => (int) $o->binding_soon === $level)->values();
            if ($rows->isNotEmpty()) $split->put($key, $rows);
        }
        // put, а не merge: у опубликованных ключи групп — числа, merge их перенумеровал бы.
        foreach ($groups as $key => $list) {
            $rest = $list->reject(fn ($o) => $o->binding_soon)->values();
            if ($rest->isNotEmpty()) $split->put($key === '' ? 'rest' : $key, $rest);
        }
        $groups = $split;
        $groupCounts['rest'] ??= collect($groupCounts)->except(['burnt', 'hot'])->sum() ?: null;
    }
    $groupTitle = fn ($key, $list) => match (true) {
        $key === '' => null,
        $key === 'burnt' => OfferController::BURNT_GROUP,
        $key === 'hot' => OfferController::HOT_GROUP,
        $key === 'rest' => 'Остальные',
        $key === 'legacy' => $ghosts->isEmpty() ? null : 'Черновики',
        str_starts_with((string) $key, 'tab:') => \App\Offers\OfferTabs::label(substr($key, 4)),
        str_starts_with((string) $key, 'park') => OfferController::PARK_GROUPS[(int) substr($key, 4)],
        str_starts_with((string) $key, 'est') => OfferController::ESTIMATE_GROUPS[(int) substr($key, 3)],
        str_starts_with((string) $key, 'np') => OfferController::REFUSED_GROUPS[(int) substr($key, 2)],
        $preset === 'slots' => $list->first()->slot_at->isPast() ? 'Выходит сейчас' : Slots::label($list->first()->slot_at),
        default => OfferController::PICK_GROUPS[$key],
    };
@endphp
<x-ui.shell title="Предложения" :heading="false" :detail="$detail">
    {{-- Шапка — одна на вкладки колеса (`x-admin.tab-head`, 17.11.2026): название-колесо и действия экрана, ряд кнопок (сортировка,
         лупа, вид, «Фильтр»), быстрые чипы и переключатели. Сброс фильтра — × у «Фильтра» (прежняя «фильтр ×» в строке названия). --}}
    <x-admin.tab-head :presets="$presets" :preset="$preset" :counts="$counts" :sections="\App\Http\Admin\OfferController::sections(auth()->user())" :sort="$sort" name="offers" :facets="$facets" search="Номер, марка, VIN, убыток"
        :views="$searching || $preset === 'legacy' ? null : ($packable ? \App\Support\ListView::SHELVED : \App\Support\ListView::ALL)" :view="$view" :select="$pick">
        <x-slot:actions>
            @if ($preset === 'legacy' && ! $searching)<x-offer.legacy-sheet/>@endif
            {{-- «Оценить» — только в «Без закупочной»: круглой «₽» с меню (22.10.2026, владелец: в «Без продажной» кнопка не нужна
                 — строка сама «Оценить», а кнопки должны влезть в строку заголовка). Из текста — сообщение или фото с номерами
                 убытка и суммами, таблица Excel. --}}
            @if ($preset === 'nofloor' && ! $searching)
                <div class="contents" data-controller="menu sheet">
                    <button type="button" class="btn btn-s btn-quiet btn-round shrink-0 text-base" data-action="menu#toggle" aria-haspopup="menu" aria-controls="rate-menu" aria-label="Оценить">₽</button>
                    <div id="rate-menu" class="menu" popover data-menu-target="list" role="menu">
                        <a href="/offers?preset={{ $preset }}&peek=first" class="menu-item" role="menuitem" data-action="menu#close"><x-ui.icon name="price" class="size-5"/>Оценить по одной</a>
                        <button type="button" class="menu-item w-full" role="menuitem" data-action="menu#close sheet#open"><x-ui.icon name="recognize" class="size-5"/>Оценить из текста или файла</button>
                    </div>
                    <x-offer.valuation-sheet/>
                </div>
            @endif
            <x-offer.export-sheet url="/offers/export" list="crm" id="offers-export"/>
            @if (auth()->user()->canCrmMail())<a href="/offers/from-mail" class="btn btn-s btn-quiet relative shrink-0 rounded-full" aria-label="Из писем"><x-ui.icon name="mail" class="size-4"/><span class="hidden sm:inline">Из писем</span><x-ui.badge href="/offers/from-mail" :badges="\App\Support\Nav::badges(auth()->user())"/></a>@endif
        </x-slot:actions>
        {{-- «+» — в строке названия (слот `add` колеса, 18.12.2026); «Оценить», выгрузка, «Из писем» — вторым рядом. --}}
        <x-slot:add>
            <form method="post" action="/offers" class="shrink-0">@csrf<button type="submit" class="btn btn-s btn-accent btn-round title-add" aria-label="Новое предложение" title="Новое предложение"><x-ui.icon name="add" class="size-5"/></button></form>
        </x-slot:add>
    </x-admin.tab-head>

    <div class="mt-4" id="list" @if ($pick) data-controller="pick" data-pick-mode data-action="click->pick#tap:capture keydown.esc@window->pick#leave pick:mode@window->pick#mode" @endif>
        {{-- После вставки номеров: что уже в сделке или в продаже — в список не попало, строкой к самой машине. --}}
        @foreach (['deals' => 'Уже в сделке', 'published' => 'В продаже'] as $part => $head)
            @if ($items = session('legacy.'.$part))
                <div class="list-head">{{ $head }} <span class="nums">{{ count($items) }}</span></div>
                <div class="list mb-6">
                    @foreach ($items as $item)
                        <a href="/offers/{{ $item['number'] }}" class="row" data-turbo-frame="_top">
                            <span class="min-w-0 flex-1"><span class="block truncate">{{ $item['title'] }}</span><span class="row-sub"><x-vendor.ref :vendor-id="$item['vendor_id']" :ref="$item['claim_ref']"/>@if ($item['manager'])<span>{{ $item['manager'] }}</span>@endif</span></span>
                            <x-ui.chevron/>
                        </a>
                    @endforeach
                </div>
            @endif
        @endforeach
        @if ($offers->isEmpty() && $ghosts->isEmpty() && ! $searching && $facets->activeCount())
            {{-- Пусто из-за фильтра (17.11.2026): так и сказать, и сбросить одним нажатием. --}}
            <x-ui.empty :href="$facets->resetUrl()" link="Сбросить фильтр">По фильтру ничего</x-ui.empty>
        @elseif ($offers->isEmpty() && $ghosts->isEmpty())
            <x-ui.empty>{{ match ($searching ? '' : $preset) { 'nofloor' => 'Закупочные заполнены', 'unpriced' => 'Всё оценено', 'estimating' => 'На оценке ничего нет', 'priced' => 'Оценённых нет', 'slots' => 'В слотах пусто', 'published' => 'Опубликованных нет', 'done' => 'Всё разобрано', 'unsorted' => 'Неразобранного нет', 'bids' => 'Подтверждений нет', 'legacy' => 'Список пуст', default => 'Предложений нет' } }}</x-ui.empty>
        @else
            @if ($pick)
                <form id="offers-pick" method="post" action="/offers/schedule" data-live-select data-price-guard="publish" data-action="turbo:submit-end->pick#done">@csrf</form>
                <div class="pick-all"><label class="row-check gap-3"><span class="check"><input type="checkbox" id="pick-all-{{ $preset }}" data-turbo-permanent data-pick-target="all" data-action="pick#pickAll"></span><span>Выбрать все</span></label></div>
            @endif
            @if ($table)
                <x-ui.table :table="$columns" id="offers" :view="$view" :portion="$offers">
                    <x-slot:head><x-table.head :table="$columns" :sort="$sort"/></x-slot:head>
                    @foreach ($groups as $key => $list)
                        @if ($title = $groupTitle($key, $list))
                            <x-table.group :table="$columns" :key="$key" :title="$title" :count="$groupCounts[$key] ?? $list->count()" :count-key="'group-'.$key">
                                <x-slot:before>@if ($pick)<label class="row-check pick-group" aria-label="Выбрать группу"><span class="check"><input type="checkbox" id="pick-group-{{ $key }}" data-turbo-permanent data-pick-target="group" data-group="{{ $key }}" data-action="pick#pickGroup"></span></label>@endif</x-slot:before>
                            </x-table.group>
                        @endif
                        @foreach ($list as $offer)<x-offer.table-row :offer="$offer" :table="$columns" :group="$pick ? $key : null" :arrive="$arrive[$offer->id] ?? null"/>@endforeach
                    @endforeach
                    @if ($ghosts->isNotEmpty())
                        <x-table.group :table="$columns" key="ghosts" title="Не заведены" :count="$ghosts->count()" count-key="ghosts"/>
                        @foreach ($ghosts as $claim)<x-offer.legacy-row :claim="$claim" :table="$columns"/>@endforeach
                    @endif
                </x-ui.table>
            @else
                @php $shelves = $view === \App\Support\ListView::SHELF && $groups->keys()->first() !== ''; @endphp
                @if ($shelves)
                    {{-- «Лентами» — пачка на ленту вбок (11.10.2026), галка пачки — в заголовке ленты. --}}
                    <div id="offers" data-controller="ticker">
                        @foreach ($groups as $key => $list)
                            <x-ui.shelf :title="$groupTitle($key, $list) ?? ''" :count="$list->count()">
                                @if ($pick)
                                    <x-slot:head><label class="row-check pick-group" aria-label="Выбрать всю пачку"><span class="check"><input type="checkbox" id="pick-group-{{ $key }}" data-turbo-permanent data-pick-target="group" data-group="{{ $key }}" data-action="pick#pickGroup"></span></label></x-slot:head>
                                @endif
                                @foreach ($list as $offer)<x-offer.crm-card :offer="$offer" :checkable="$pick" :group="$pick ? $key : null"/>@endforeach
                            </x-ui.shelf>
                        @endforeach
                    </div>
                @else
                @foreach ($groups as $key => $list)
                    @if ($title = $groupTitle($key, $list))<h2 class="box-title flex items-center gap-2 {{ $loop->first ? '' : 'mt-6' }}">@if ($pick)<label class="row-check pick-group" aria-label="Выбрать группу"><span class="check"><input type="checkbox" id="pick-group-{{ $key }}" data-turbo-permanent data-pick-target="group" data-group="{{ $key }}" data-action="pick#pickGroup"></span></label>@endif{{ $title }} <span class="nums text-ink-muted">{{ $list->count() }}</span></h2>@endif
                    <div @if ($loop->first) id="offers" @endif class="{{ \App\Support\ListView::containerClass($view) }}" data-controller="ticker">
                        @foreach ($list as $offer)<x-offer.crm-card :offer="$offer" :checkable="$pick" :group="$pick ? $key : null" :arrive="$arrive[$offer->id] ?? null"/>@endforeach
                    </div>
                @endforeach
                @endif
            @endif
            <div class="mt-8"><x-ui.pager :of="$offers" :sizes="\App\Support\ListView::perSizes($view)"/></div>
            {{-- Сделали последнюю — тост ведёт дальше по шагу (detail_controller#advance); модератору дальше ничего нет. --}}
            @if (in_array($preset, ['unpriced', 'estimating'], true) && ! $searching)
                <a href="/offers?preset=priced" data-advance-done hidden>Все оценены, дальше «Оцененные»</a>
            @elseif ($preset === 'nofloor' && ! $searching && $admin)
                <a href="/offers?preset=unpriced" data-advance-done hidden>Закупочные заполнены, дальше «Без продажной цены»</a>
            @elseif ($preset === 'nofloor' && ! $searching)
                <span data-advance-done hidden>Закупочные заполнены</span>
            @elseif ($preset === 'bids' && ! $searching)
                <span data-advance-done hidden>Подтверждения разобраны</span>
            @elseif ($preset === 'done' && ! $searching)
                <span data-advance-done hidden>Всё разобрано</span>
            @endif
            @if ($pick && $preset === 'unpriced')
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <x-offer.estimate-pack :managers="\App\Offers\AudienceRules::people()"/>
                </x-ui.action-bar>
            @elseif ($pick && $preset === 'priced')
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" class="min-w-0 flex-1" data-action="sheet#open">Выставить в продажу <span class="nums" data-pick-target="count"></span></x-ui.button>
                        <x-offer.publish-sheet id="offers-send" form="offers-pick" :pack="$exclusivePack ?? null"/>
                    </div>
                </x-ui.action-bar>
            @elseif ($pick && $preset === 'done')
                {{-- «Без подтверждений» пачкой (06.11.2026): вернуть с одним сроком (цены и кому — у каждой свои) или в архив. --}}
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <x-ui.button form="offers-pick" formaction="/offers/archive" variant="secondary" class="min-w-0 flex-1 md:flex-none" data-turbo-confirm="Убрать в архив?" data-turbo-confirm-text="Отмеченные уйдут в «Архив», оттуда их можно вернуть в черновики" data-turbo-confirm-label="В архив">В архив</x-ui.button>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" class="min-w-0 flex-1 md:flex-none" data-action="sheet#open">Вернуть в продажу <span class="nums" data-pick-target="count"></span></x-ui.button>
                        <x-ui.sheet id="offers-relist" title="Вернуть в продажу">
                            <div class="flex flex-col gap-4">
                                <div class="list-head">Срок показа</div>
                                <div class="list">
                                    @foreach ([3 => '3 дня', 7 => 'Неделя'] as $term => $label)
                                        <label class="row row-check">
                                            <span class="min-w-0 flex-1">{{ $label }}, до {{ \App\Support\Ago::day(\App\Offers\Slots::closeFor(now(), $term), true) }}</span>
                                            <span class="check"><input type="radio" name="term" value="{{ $term }}" form="offers-pick" @checked($term === 3)></span>
                                        </label>
                                    @endforeach
                                </div>
                                <p class="text-sm text-ink-muted">Цены и кому показывать останутся как в прошлый раз у каждой, срок не позже обязывающего</p>
                                <x-ui.button block form="offers-pick" formaction="/offers/relist" data-action="sheet#close">Вернуть в продажу</x-ui.button>
                            </div>
                        </x-ui.sheet>
                    </div>
                </x-ui.action-bar>
            @elseif ($pick && $preset === 'archive')
                {{-- Архив — навсегда, со всем связанным (кадры, документы, сделки, чаты, счета): только админу, с подтверждением. --}}
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <x-ui.button form="offers-pick" formaction="/offers/purge" variant="danger" class="min-w-0 flex-1" data-turbo-confirm="Удалить навсегда? Фото, документы, сделки, чаты и счета по ним удалятся без возврата" data-turbo-confirm-label="Удалить">Удалить навсегда <span class="nums" data-pick-target="count"></span></x-ui.button>
                </x-ui.action-bar>
            @elseif ($pick)
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <x-ui.button form="offers-pick" formaction="/offers/unschedule" variant="secondary" class="min-w-0 flex-1">Убрать из слота</x-ui.button>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" class="min-w-0 flex-1" data-action="sheet#open">Перенести <span class="nums" data-pick-target="count"></span></x-ui.button>
                        <x-offer.publish-sheet id="offers-move" form="offers-pick" title="Перенести" move/>
                    </div>
                </x-ui.action-bar>
            @endif
        @endif
    </div>
    {{-- «Продано» / «Оплачено» во «Все» — одна шторка на страницу (ячейки строк её открывают). --}}
    @if (\App\Http\Admin\OfferController::summary($preset) !== null && auth()->user()->canEditDeals())<x-deal.dates-sheet/>@endif
    {{-- Окно писем для карточки «Письма» в карточке строки. --}}
    <x-mail.window/>
</x-ui.shell>
