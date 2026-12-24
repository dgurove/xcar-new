{{-- Logistics XCAR — вывоз: одна таблица (18.10.2026, владелец: «полноценная, удобная»). Столбцы — по человеку и вкладке
     (`TransportController::columns`): ведущим логистику (админ, модераторы) — вендор с номером убытка, продажа, кому
     везти, когда поступила; по умолчанию новые сверху, сортировка каждым заголовком. Нажатие — карточка рядом (ПК —
     колонкой, телефон — листом снизу). На «Без исполнителя» у ведущих галочки: «Назначить (N)» логисту или нашим, «Уже
     вывезли» задним числом и «Отменить» с причиной (число — у главной, три с числом на телефоне не влезали). «Готово» и «Все» — страницами. --}}
<x-ui.shell title="Вывоз" :phone-heading="false" :detail="$detail">
    <x-ui.toolbar :pills="$pills" :pill="$preset" pill-param="preset" :pill-home="$home" :counts="$counts" name="transports" :sort="$sort" :facets="$facets" search="{{ auth()->user()->leadsLogistics() ? 'Марка, VIN, убыток, владелец, трек' : 'Марка, VIN, владелец, трек' }}" search-target="#transports">
        @if (auth()->user()->isLogist())
            {{-- Своя заявка логиста — от его заказчика (18.10.2026). --}}
            <x-slot:actions>
                <a href="/transports/new" class="btn btn-s btn-accent btn-round shrink-0" aria-label="Новая заявка"><x-ui.icon name="add" class="size-5"/></a>
            </x-slot:actions>
        @endif
    </x-ui.toolbar>
    <x-reach.card title="Чтобы не пропускать вывозы"/>
    <div id="transports" class="mt-4" @if ($pick) data-controller="pick" @endif>
        @if ($transports->isEmpty())
            @if ($outside->isNotEmpty() || $bare->isNotEmpty())
            @elseif ($facets->active())
                <x-ui.empty class="mt-6" :href="$facets->resetUrl()" link="Сбросить фильтр">По фильтру ничего</x-ui.empty>
            @elseif ($facets->searching())
                <x-ui.empty class="mt-6">Ничего не нашлось</x-ui.empty>
            @else
                <x-ui.empty class="mt-6">{{ match ($preset) { 'mail' => 'Новых писем о вывозе нет', 'new' => 'Всем вывозам выбран исполнитель', 'logist' => 'Логист всех назначил', 'work', 'moving' => 'Вывозов в работе нет', 'early' => 'Поставщики согласовали все вывозы', default => 'Вывозов нет' } }}</x-ui.empty>
            @endif
        @else
            @if ($pick)
                <div class="pick-all"><label class="row-check gap-3"><span class="check"><input type="checkbox" id="pick-all-transports" data-turbo-permanent data-pick-target="all" data-action="pick#pickAll"></span><span>Выбрать все</span></label></div>
            @endif
            <x-ui.table :table="$columns" id="transports-table">
                <x-slot:head><x-table.head :table="$columns" :sort="$sort"/></x-slot:head>
                @foreach ($transports as $t)<x-logistics.row :t="$t" :table="$columns" :preset="$preset"/>@endforeach
            </x-ui.table>
            @if ($transports instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)<x-ui.pager :of="$transports"/>@endif
            @if ($pick)
                <x-ui.action-bar class="action-bar--pick" data-pick-target="bar" hidden>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" variant="secondary" class="min-w-0 flex-1" data-action="sheet#open">Отменить</x-ui.button>
                        <x-ui.sheet id="transports-cancel" title="Отменить вывоз">
                            <form method="post" action="/transports/cancel" class="flex flex-col gap-4" data-action="formdata->pick#carry">
                                @csrf
                                <div class="fields"><x-ui.field name="reason" id="transports-cancel-reason" label="Причина" type="textarea"/></div>
                                <x-ui.button type="submit" variant="danger" block>Отменить вывоз</x-ui.button>
                            </form>
                        </x-ui.sheet>
                    </div>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" variant="secondary" class="min-w-0 flex-1" data-action="sheet#open">Уже вывезли</x-ui.button>
                        <x-ui.sheet id="transports-backdate" title="Уже вывезли" tall>
                            <x-logistics.backdate-form action="/transports/backdate" prefix="batch-backdate" data-action="formdata->pick#carry">@method('PUT')</x-logistics.backdate-form>
                        </x-ui.sheet>
                    </div>
                    <div class="contents" data-controller="sheet">
                        <x-ui.button type="button" class="min-w-0 flex-[1.4]" data-action="sheet#open">Назначить <span class="nums" data-pick-target="count"></span></x-ui.button>
                        <x-ui.sheet id="transports-assign" title="Назначить вывоз">
                            <x-logistics.assign-form action="/transports/executor" prefix="batch" :route="false" data-action="formdata->pick#carry">@method('PUT')</x-logistics.assign-form>
                        </x-ui.sheet>
                    </div>
                </x-ui.action-bar>
            @endif
        @endif
        {{-- Лупа находит всегда (01.12.2026): вывозы вне выбранного фильтра и машины без вывоза — своими группами под найденным. --}}
        @if ($outside->isNotEmpty())
            <section class="mt-6">
                <h2 class="list-head">Вне фильтра <span class="nums text-ink-muted">{{ $outside->count() }}</span><a href="{{ $facets->resetUrl() }}" class="ml-auto text-sm font-normal text-accent-text" data-turbo-action="replace" data-turbo-prefetch="false">Сбросить фильтр</a></h2>
                <x-ui.table :table="$columns" id="transports-outside">
                    <x-slot:head><x-table.head :table="$columns" :sort="$sort"/></x-slot:head>
                    @foreach ($outside as $t)<x-logistics.row :t="$t" :table="$columns" preset="all"/>@endforeach
                </x-ui.table>
            </section>
        @endif
        @if ($bare->isNotEmpty())
            <section class="mt-6">
                <h2 class="list-head">Вывоз не заведён</h2>
                <div class="list">
                    @foreach ($bare as $offer)
                        @php $blocker = \App\Logistics\Actions\OpenPickup::blocker($offer); @endphp
                        <div class="row">
                            <x-ui.cat-icon :category="$offer->category()"/>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate">{{ $offer->title() }}</span>
                                <span class="row-sub"><x-vendor.ref :vendor="$offer->vendor" :ref="$offer->car?->claim_ref"/> {{ $blocker ?? $offer->crmTab() }}</span>
                            </span>
                            @unless ($blocker)
                                <form method="post" action="/transports/open/{{ $offer->number }}" class="shrink-0">
                                    @csrf<x-ui.button size="s">Завести вывоз</x-ui.button>
                                </form>
                            @endunless
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
    @if (auth()->user()->canCrmMail())<x-mail.window/>@endif
</x-ui.shell>
