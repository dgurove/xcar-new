{{-- Шторка «Заморозить доступ» страницы менеджера (`x-admin.user-freeze as="act"`), по открытию: его долги галками, самые долгие
     первыми; уже замороженные отмечены снежинкой и кем поставлены. У строки — логотип вендора и номер убытка (`x-vendor.ref`); сверху
     фильтр-чипы «Поставщик ▾» и «Что ждём ▾» с галками, как в списках (03.12.2026, владелец: Катя хотела заморозить Макарову только
     Совкомбанк, а отобрать было нечем) — `freeze_filter_controller`: скрытая строка снимается и в форму не уходит. --}}
@php
    $debts = \App\Offers\Debts\ManagerDebts::of($user);
    // «Оплатить подбор 98 000 ₽» и «… 40 000 ₽» — один чип: сумма отрезана.
    $stage = fn ($d) => trim((string) preg_replace('/\s+[\d\s\x{00A0}]+\s*₽.*$/u', '', \App\Users\Wording::mine($d->task)));
    $vendors = $debts->groupBy(fn ($d) => (int) $d->deal->offer?->vendor_id)->map(fn ($g) => [$g->first()->deal->offer?->vendor, $g->count()])->sortByDesc(fn ($v) => $v[1]);
    $stages = $debts->groupBy($stage)->map->count()->sortDesc();
    $taken = \App\Offers\Debts\DebtFreeze::open()->where('manager_id', $user->id)->with('author')->get()->mapWithKeys(fn ($f) => [$f->deal_id.':'.$f->key => $f]);
    $free = $debts->reject(fn ($d) => $taken->has($d->deal->id.':'.$d->key))->count();
@endphp
<turbo-frame id="user-freeze-list-{{ $user->id }}" class="block text-left">
    @if ($debts->isEmpty())
        <p class="text-left text-sm text-ink-muted">Сейчас ни в одной сделке не ход менеджера</p>
    @else
        <form method="post" action="/settings/users/{{ $user->id }}/freeze" class="flex flex-col gap-3 text-left" data-turbo-frame="_top" data-controller="freeze-filter">
            @csrf
            @php
                $groups = collect([
                    ['vendor', 'Поставщик', $vendors->map(fn ($v, $id) => ['value' => (string) $id, 'label' => $v[0]?->name ?? 'Без поставщика', 'vendor' => $v[0], 'n' => $v[1]])],
                    ['stage', 'Что ждём', $stages->map(fn ($n, $name) => ['value' => (string) $name, 'label' => $name, 'vendor' => null, 'n' => $n])],
                ])->filter(fn ($g) => $g[2]->count() > 1);
            @endphp
            @if ($groups->isNotEmpty() || $free > 1)
                {{-- Чипы — как `x-ui.facet-chip` списков: «Поставщик ▾» → галки с числом, всё отмечено — без фильтра, «Показать N»;
                     выбрано — значение лаймом и ×. Только в браузере: список уже весь в шторке. --}}
                <div class="flex items-center gap-3">
                    <div class="freeze-chips">
                    @foreach ($groups as [$key, $title, $options])
                        @php $sid = 'freeze-'.$user->id.'-'.$key; @endphp
                        <div class="contents" data-controller="sheet">
                            <button type="button" class="pill !pr-2.5 bg-surface-3 text-ink" data-action="sheet#open" aria-controls="{{ $sid }}" data-freeze-filter-target="chip" data-group="{{ $key }}">{{ $title }}<x-ui.icon name="chevron-down" class="size-4"/></button>
                            <span class="pill facet-on" aria-current="true" hidden data-freeze-filter-target="chipOn" data-group="{{ $key }}" data-title="{{ $title }}">
                                <button type="button" class="facet-open" data-action="sheet#open" aria-controls="{{ $sid }}" data-freeze-filter-target="chipLabel"></button>
                                <button type="button" class="facet-x" aria-label="Снять «{{ $title }}»" data-action="freeze-filter#clear" data-group="{{ $key }}"><x-ui.icon name="x" class="size-3.5"/></button>
                            </span>
                            <x-ui.sheet :id="$sid" :title="$title" anchor>
                                <div class="facet-tools">
                                    <button type="button" class="facet-all" data-group="{{ $key }}" data-freeze-filter-target="allOpts" data-action="freeze-filter#every">Исключить все</button>
                                </div>
                                <div class="list mb-3">
                                    @foreach ($options as $o)
                                        <label class="row row-check" data-freeze-filter-target="option" data-group="{{ $key }}" data-value="{{ $o['value'] }}">
                                            @if ($o['vendor'])<x-vendor.logo :vendor="$o['vendor']" class="facet-mark size-7 shrink-0"/>@endif
                                            <span class="min-w-0 flex-1 truncate" data-label>{{ $o['label'] }}</span>
                                            <span class="nums text-sm text-ink-muted" data-count>{{ $o['n'] }}</span>
                                            <span class="check"><input type="checkbox" value="{{ $o['value'] }}" checked data-freeze-filter-target="tick" data-group="{{ $key }}" data-action="freeze-filter#tick"></span>
                                        </label>
                                    @endforeach
                                </div>
                                <div class="facet-submit">
                                    <button type="button" class="btn btn-accent w-full" data-group="{{ $key }}" data-freeze-filter-target="show" data-action="freeze-filter#show">Показать <span class="nums">{{ $debts->count() }}</span></button>
                                </div>
                            </x-ui.sheet>
                        </div>
                    @endforeach
                    </div>
                    {{-- «Выбрать все» / «Снять все» — словом над столбцом галок, как `.facet-all` фильтра (владелец: строкой с жирным
                         и большой галкой — не так делают). Чипы не влезли — листаются вбок, слово остаётся в строке. --}}
                    @if ($free > 1)<button type="button" class="facet-all ml-auto" data-freeze-filter-target="all" data-action="freeze-filter#all">Выбрать все</button>@endif
                </div>
            @endif
            <div class="list">
                @foreach ($debts as $d)
                    @php $was = $taken[$d->deal->id.':'.$d->key] ?? null; @endphp
                    <label @class(['row', 'row-check' => ! $was]) data-freeze-filter-target="row" data-vendor="{{ (int) $d->deal->offer?->vendor_id }}" data-stage="{{ $stage($d) }}">
                        <span class="min-w-0 flex-1">
                            <span class="block truncate">{{ $d->deal->offer?->titleWithYear() }}</span>
                            <x-vendor.ref class="row-sub" :vendor="$d->deal->offer?->vendor" :ref="$d->deal->offer?->claim_ref"/>
                            <span class="row-sub">{{ \App\Users\Wording::mine($d->task) }}</span>
                        </span>
                        <span class="freeze-side">
                            @if ($d->since)<span class="nums block text-danger">{{ \App\Support\Ago::since($d->since, hours: true) }}</span>@endif
                            @if ($was)<span class="block text-ink-muted">{{ $was->author?->shortName() }}</span>@endif
                        </span>
                        @if ($was)
                            <span class="ice-line-dot !size-6"><x-ice.flake class="size-3.5"/></span>
                        @else
                            <span class="check"><input type="checkbox" name="picks[]" value="{{ $d->deal->id }}:{{ $d->key }}" data-freeze-filter-target="box" data-action="freeze-filter#sync"></span>
                        @endif
                    </label>
                @endforeach
            </div>
            @if ($free)
                <div class="sheet-foot"><button type="submit" class="btn btn-ice btn-block gap-2" data-freeze-filter-target="submit"><x-ice.flake class="size-5"/><span data-freeze-filter-target="label">Заморозить</span></button></div>
            @endif
        </form>
    @endif
</turbo-frame>
