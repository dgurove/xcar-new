{{-- Страховая в «Настройках → B2B» (01.12.2026, `Admin\B2bController::show`; владелец выбрал из макетов вариант Б: «условия
     столбцами — сразу видно, что за какую наценку»). Сверху — условия: строки — наценка, переоценки, торги, сроки, своё текстом;
     столбец — условие, его название — кнопка шторки правки (`emit` → `b2b-term-N:open`); скрытое от страховой — бледным с «выкл».
     На телефоне таблица листается вбок, подписи строк закреплены. Первое условие — по умолчанию (`B2bTerm::defaultFor`). Ниже —
     сотрудники страховой: свои логины, «Новый пароль», закрыть вход. --}}
@php
    use App\Offers\Pricing;
    use App\Support\Ago;
    use App\Support\Plural;
    $days = fn (?int $n, bool $work = false) => $n ? $n.' '.($work ? 'раб. ' : '').Plural::of($n, ['день', 'дня', 'дней']) : null;
    $rows = [
        'Наценка' => fn ($t) => implode("\n", explode(', ', $t->rulesLabel())),
        'Переоценки' => fn ($t) => $t->final_price ? 'нет, цена окончательная' : 'возможны',
        'Торги' => fn ($t) => $t->no_auction ? 'без торгов' : 'возможны',
        'Срок обязывающего' => fn ($t) => $days($t->binding_days),
        'Оплата' => fn ($t) => $t->pay_days ? 'за '.$days($t->pay_days, true) : null,
        'Вывоз' => fn ($t) => $t->pickup_days ? 'за '.$days($t->pickup_days) : null,
        'Ещё' => fn ($t) => $t->note,
    ];
    $sheets = $terms->map(fn ($t) => ['id' => 'b2b-term-'.$t->id, 'term' => $t])->push(['id' => 'b2b-term-new', 'term' => null]);
@endphp
<x-ui.cabinet :title="$vendor->name" :back="['B2B', '/settings/b2b']" :phone-heading="false">
    <div class="flex items-center gap-3">
        <x-vendor.logo :vendor="$vendor" class="size-9"/>
        <h1 class="min-w-0 flex-1 truncate text-2xl leading-tight">{{ $vendor->name }}</h1>
    </div>

    <h2 class="list-head mt-6">Условия
        <button type="button" class="ml-auto text-sm font-medium text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-term-new:open">+ Условие</button>
    </h2>
    <div class="b2b-terms">
        <table>
            <thead>
                <tr>
                    <th scope="col"></th>
                    @foreach ($terms as $t)
                        <th scope="col" @class(['is-off' => ! $t->active])>
                            {{-- Правка — значком у названия и нажатием по любой клетке столбца (01.12.2026, владелец: «а как тут редактировать»). --}}
                            <button type="button" class="b2b-term-name" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-term-{{ $t->id }}:open">{{ $t->name }}<x-ui.icon name="edit" class="b2b-term-edit size-4"/></button>
                            @unless ($t->active)<span class="tag">выкл</span>@endunless
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $label => $value)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        @foreach ($terms as $t)
                            @php $v = $value($t); @endphp
                            <td @class(['b2b-term-cell', 'is-off' => ! $t->active, $loop->parent->first ? 'whitespace-pre' : 'whitespace-pre-line', 'text-ink-muted' => blank($v)]) data-controller="emit" data-action="click->emit#send" data-emit-event-param="b2b-term-{{ $t->id }}:open">{{ $v ?? 'нет' }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @foreach ($sheets as $s)
        @php
            $t = $s['term'];
            $sid = $s['id'];
            $mine = old('_sheet') === $sid;
            $first = $t && $terms->first()?->is($t);
            $rules = $t?->rules() ?? $terms->first()?->rules() ?? Pricing::rulesFor($vendor);
        @endphp
        <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
            <x-ui.sheet :id="$sid" :title="$t?->name ?? 'Новое условие'">
                <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms{{ $t ? '/'.$t->id : '' }}" class="flex flex-col gap-4">
                    @csrf @if ($t) @method('put') @endif
                    <div class="fields">
                        <x-ui.field name="name" :id="$sid.'-name'" :sheet="$sid" label="Название" :value="$t?->name" required/>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <x-b2b.rules-rows :rules="$rules"/>
                        @if ($mine)
                            @error('floor_rules')<span class="field-error">{{ $message }}</span>@enderror
                        @endif
                    </div>
                    <x-ui.check name="final_price" :checked="(bool) $t?->final_price" :old="$mine">Цена окончательная, без переоценок</x-ui.check>
                    <x-ui.check name="no_auction" :checked="(bool) $t?->no_auction" :old="$mine">Без торгов</x-ui.check>
                    <div class="fields">
                        <x-ui.field name="binding_days" :id="$sid.'-binding'" :sheet="$sid" label="Срок обязывающего, дней" :value="$t?->binding_days" inputmode="numeric"/>
                        <x-ui.field name="pay_days" :id="$sid.'-pay'" :sheet="$sid" label="Оплата, рабочих дней" :value="$t?->pay_days" inputmode="numeric"/>
                        <x-ui.field name="pickup_days" :id="$sid.'-pickup'" :sheet="$sid" label="Вывоз, дней" :value="$t?->pickup_days" inputmode="numeric"/>
                        <x-ui.field name="note" type="textarea" :id="$sid.'-note'" :sheet="$sid" label="Ещё условия" :value="$t?->note" rows="2"/>
                    </div>
                    <x-ui.check name="active" :checked="$t ? $t->active : true" :old="$mine">Показывать страховой</x-ui.check>
                    <x-ui.check name="first" :checked="$first" :old="$mine">По умолчанию, по нему закупочная из писем и СМС</x-ui.check>
                    @if ($mine)
                        @error('active')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                    <x-ui.sheet-foot>{{ $t ? 'Сохранить' : 'Добавить' }}</x-ui.sheet-foot>
                </form>
                @if ($t && $terms->count() > 1)
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms/{{ $t->id }}" class="mt-2" data-turbo-confirm="Удалить условие «{{ $t->name }}»? У отправленных цен оно останется" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <x-ui.button variant="ghost" block class="text-danger">Удалить условие</x-ui.button>
                    </form>
                @endif
            </x-ui.sheet>
        </div>
    @endforeach

    <h2 class="list-head mt-8">Сотрудники</h2>
    <div class="list">
        <div data-controller="sheet">
            <x-ui.sheet-row>
                <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-white"><x-ui.icon name="plus" class="size-4"/></span>
                <span class="min-w-0 flex-1 text-accent-text">Сотрудник</span>
            </x-ui.sheet-row>
            <x-ui.sheet id="b2b-person-new" title="Новый сотрудник">
                <form method="post" action="/settings/b2b/{{ $vendor->id }}/people" class="flex flex-col gap-4">
                    @csrf
                    <div class="fields">
                        <x-ui.field name="first_name" id="b2b-person-first" sheet="b2b-person-new" label="Имя" required/>
                        <x-ui.field name="last_name" id="b2b-person-last" sheet="b2b-person-new" label="Фамилия"/>
                        <x-ui.field name="person_login" id="b2b-person-login" sheet="b2b-person-new" label="Логин" placeholder="от названия, если пусто" autocapitalize="off" autocomplete="off"/>
                    </div>
                    <x-ui.sheet-foot>Добавить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
        @foreach ($people as $p)
            @php $closed = ! $p->isSupplier(); @endphp
            <div data-controller="sheet">
                <x-ui.sheet-row class="{{ $closed ? 'opacity-60' : '' }}">
                    <x-ui.avatar :user="$p" :size="32"/>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate">{{ $p->name }}</span>
                        <span class="row-sub">{{ $p->login }}@if ($closed), вход закрыт@endif</span>
                    </span>
                    <span class="shrink-0 text-sm text-ink-muted">{{ $p->seen_at ? Ago::html($p->seen_at) : 'не входил' }}</span>
                    <x-ui.chevron/>
                </x-ui.sheet-row>
                <x-ui.sheet :id="'b2b-person-'.$p->id" :title="$p->name">
                    <div class="flex flex-col gap-2">
                        <p class="px-1 text-sm text-ink-muted">Логин {{ $p->login }}</p>
                        @unless ($closed)
                            <form method="post" action="/settings/b2b/{{ $vendor->id }}/people/{{ $p->id }}/password" data-turbo-confirm="Новый пароль? Старый перестанет работать">
                                @csrf
                                <x-ui.button variant="quiet" block><x-ui.icon name="key" class="size-5"/>Новый пароль</x-ui.button>
                            </form>
                        @endunless
                        <form method="post" action="/settings/b2b/{{ $vendor->id }}/people/{{ $p->id }}/access" @unless ($closed) data-turbo-confirm="Закрыть вход {{ $p->shortName() }}? Выйдет со всех устройств" data-turbo-confirm-danger @endunless>
                            @csrf
                            <input type="hidden" name="close" value="{{ $closed ? 0 : 1 }}">
                            <x-ui.button :variant="$closed ? 'quiet' : 'ghost'" block class="{{ $closed ? '' : 'text-danger' }}">{{ $closed ? 'Открыть вход' : 'Закрыть вход' }}</x-ui.button>
                        </form>
                    </div>
                </x-ui.sheet>
            </div>
        @endforeach
    </div>
</x-ui.cabinet>
