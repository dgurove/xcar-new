{{-- Страховая в «Настройках → B2B» (01.12.2026, `Admin\B2bController::show`). **Наценки матрицей** (начальник: «как в этом диапазоне
     параллельную надбавку +100к проставить и написать условия… или 150к или 8 %, что меньше», «матрицу формировать»; владелец
     выбрал макет v2): строки — диапазоны оценки, столбцы — варианты (`B2bTerm`), в клетке — надбавка (`Pricing::stepLabel`),
     ниже — **условия строками** (01.12.2026, владелец: «как удобнее вводить дополнительные приколюхи текстовые»; макет v2):
     встроенные (`SaveB2bConditions::BUILTIN`) и свои (`B2bCondition`), в клетке «✓», значение или «нет». На ПК — таблица, на
     телефоне — разделы по диапазонам и условиям, список «Варианты». Клетка, диапазон, условие и вариант правятся окном поверх
     (`emit` → `…:open`): клетка наценки — `SaveB2bMatrix::cell` («Рубли | Проценты | Оба», при «Оба» — «Что меньше | Что больше»,
     пример суммы — `markup_cell_controller`), клетка условия — «Нет | Есть» и значение (`SaveB2bConditions::set`), «+ Условие» —
     название, «Галочка | Со значением», отметки у вариантов, диапазон — граница и «Убрать», вариант — название, показ, порядок. Ниже — сотрудники страховой: свои логины, «Новый пароль», закрыть вход. --}}
@php
    use App\Offers\Pricing;
    use App\Support\Ago;
    use App\Support\Money;
    use App\Vendors\Actions\SaveB2bConditions;
    use App\Vendors\Actions\SaveB2bMatrix;
    use App\Vendors\B2bTerm;
    $ranges = range(0, count($bounds));
    $rangeLabel = fn (int $i) => SaveB2bMatrix::rangeLabel($bounds, $i);
    // Строки условий: встроенные, затем свои — ключ клетки, название, вид, своё ли.
    $condRows = collect(SaveB2bConditions::BUILTIN)->map(fn ($b, $key) => ['key' => $key, 'name' => $b[0], 'kind' => $b[1], 'own' => null])->values()
        ->merge($conditions->map(fn ($c) => ['key' => 'c'.$c->id, 'name' => $c->name, 'kind' => $c->kind, 'own' => $c]));
    // Пример суммы в окне клетки — оценка внутри диапазона, круглая.
    $sample = function (int $i) use ($bounds) {
        $from = $bounds[$i - 1] ?? 0;
        $to = $bounds[$i] ?? null;
        $v = $to ? ($from ? ($from + $to) / 2 : $to * 0.8) : ($from ? $from * 1.5 : 1_000_000);

        return (int) (round($v / 10_000) * 10_000);
    };
    $sheets = $terms->map(fn ($t) => ['id' => 'b2b-term-'.$t->id, 'term' => $t])->push(['id' => 'b2b-term-new', 'term' => null]);
@endphp
<x-ui.cabinet :title="$vendor->name" :back="['B2B', '/settings/b2b']" :phone-heading="false">
    <div class="flex items-center gap-3">
        <x-vendor.logo :vendor="$vendor" class="size-9"/>
        <h1 class="min-w-0 flex-1 truncate text-2xl leading-tight">{{ $vendor->name }}</h1>
    </div>

    <h2 class="list-head mt-6">Варианты
        <span class="ml-auto flex items-center gap-4">
            <button type="button" class="text-sm font-medium text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-term-new:open">+ Вариант</button>
            <form method="post" action="/settings/b2b/{{ $vendor->id }}/ranges" class="contents">@csrf<button class="text-sm font-medium text-accent-text">+ Диапазон</button></form>
        </span>
    </h2>
    @error('below')<p class="field-error mb-2">{{ $message }}</p>@enderror

    {{-- ПК: матрица. --}}
    <div class="b2b-matrix max-md:hidden">
        <table>
            <thead>
                <tr>
                    <th scope="col"></th>
                    @foreach ($terms as $t)
                        <th scope="col" @class(['is-off' => ! $t->active])>
                            <button type="button" class="b2b-hit" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-term-{{ $t->id }}:open">{{ $t->name }}</button>
                            @unless ($t->active)<span class="b2b-off">скрыт</span>@endunless
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                <tr class="b2b-sec"><th scope="rowgroup" colspan="{{ $terms->count() + 1 }}">Наценка</th></tr>
                @foreach ($ranges as $i)
                    <tr>
                        <th scope="row"><button type="button" class="b2b-hit" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-range-{{ $i }}:open">{{ $rangeLabel($i) }}</button></th>
                        @foreach ($terms as $t)
                            <td @class(['is-off' => ! $t->active])><button type="button" class="b2b-hit nums" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cell-{{ $t->id }}-{{ $i }}:open">{{ Pricing::stepLabel($t->rules()[$i] ?? [null, 0, 0]) }}</button></td>
                        @endforeach
                    </tr>
                @endforeach
                <tr class="b2b-sec"><th scope="rowgroup" colspan="{{ $terms->count() + 1 }}">Условия</th></tr>
                @foreach ($condRows as $r)
                    <tr>
                        <th scope="row">
                            @if ($r['own'])
                                <button type="button" class="b2b-hit b2b-wrap" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cond-{{ $r['own']->id }}:open">{{ $r['name'] }}</button>
                            @else
                                <span class="b2b-hit b2b-wrap">{{ $r['name'] }}</span>
                            @endif
                        </th>
                        @foreach ($terms as $t)
                            @php $v = SaveB2bConditions::cell($t, $r['key']); @endphp
                            <td @class(['is-off' => ! $t->active])><button type="button" @class(['b2b-hit b2b-wrap', 'b2b-yes' => $v === '✓', 'text-ink-muted' => $v === null]) data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cc-{{ $t->id }}-{{ $r['key'] }}:open">{{ $v ?? 'нет' }}</button></td>
                        @endforeach
                    </tr>
                @endforeach
                <tr class="b2b-add"><th scope="row" colspan="{{ $terms->count() + 1 }}"><button type="button" class="b2b-hit text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cond-new:open">+ Условие</button></th></tr>
            </tbody>
        </table>
    </div>

    {{-- Телефон: раздел на диапазон, ниже — варианты с условиями. --}}
    <div class="md:hidden">
        @foreach ($ranges as $i)
            <h3 class="list-head mt-4 text-sm font-normal text-ink-muted">{{ $rangeLabel($i) }}
                <button type="button" class="ml-auto text-sm text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-range-{{ $i }}:open">изменить</button>
            </h3>
            <div class="list">
                @foreach ($terms as $t)
                    <button type="button" @class(['row text-left', 'text-ink-muted' => ! $t->active]) data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cell-{{ $t->id }}-{{ $i }}:open">
                        <span class="min-w-0 flex-1 truncate">{{ $t->name }}</span>
                        <span class="nums">{{ Pricing::stepLabel($t->rules()[$i] ?? [null, 0, 0]) }}</span>
                        <x-ui.chevron/>
                    </button>
                @endforeach
            </div>
        @endforeach
        <h2 class="list-head mt-8">Условия
            <button type="button" class="ml-auto text-sm font-medium text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cond-new:open">+ Условие</button>
        </h2>
        @foreach ($condRows as $r)
            <h3 class="list-head mt-4 text-sm font-normal text-ink-muted"><span class="min-w-0 flex-1">{{ $r['name'] }}</span>
                @if ($r['own'])<button type="button" class="ml-3 shrink-0 text-sm text-accent-text" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cond-{{ $r['own']->id }}:open">изменить</button>@endif
            </h3>
            <div class="list">
                @foreach ($terms as $t)
                    @php $v = SaveB2bConditions::cell($t, $r['key']); @endphp
                    <button type="button" @class(['row text-left', 'text-ink-muted' => ! $t->active]) data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-cc-{{ $t->id }}-{{ $r['key'] }}:open">
                        <span class="min-w-0 flex-1 truncate">{{ $t->name }}</span>
                        <span @class(['nums', 'b2b-yes' => $v === '✓', 'text-ink-muted' => $v === null])>{{ $v ?? 'нет' }}</span>
                        <x-ui.chevron/>
                    </button>
                @endforeach
            </div>
        @endforeach
        <h2 class="list-head mt-8">Названия и показ</h2>
        <div class="list">
            @foreach ($terms as $t)
                <button type="button" class="row text-left" data-controller="emit" data-action="emit#send" data-emit-event-param="b2b-term-{{ $t->id }}:open">
                    <span class="min-w-0 flex-1 truncate">{{ $t->name }}</span>
                    @unless ($t->active)<span class="text-sm text-ink-muted">скрыт</span>@endunless
                    <x-ui.chevron/>
                </button>
            @endforeach
        </div>
    </div>

    {{-- Окна клеток. --}}
    @foreach ($terms as $t)
        @foreach ($ranges as $i)
            @php
                $sid = 'b2b-cell-'.$t->id.'-'.$i;
                $rule = $t->rules()[$i] ?? [null, 0, 0];
                $kind = ($rule[3] ?? null) ? 'both' : ($rule[2] ? 'pct' : 'rub');
            @endphp
            <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
                <x-ui.sheet :id="$sid" :title="$t->name.', '.$rangeLabel($i)">
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/cells" class="flex flex-col gap-4" data-controller="markup-cell" data-markup-cell-sample-value="{{ $sample($i) }}">
                        @csrf @method('put')
                        <input type="hidden" name="term" value="{{ $t->id }}">
                        <input type="hidden" name="range" value="{{ $i }}">
                        <div class="segment">
                            @foreach (['rub' => 'Рубли', 'pct' => 'Проценты', 'both' => 'Оба'] as $k => $l)
                                <label><input type="radio" name="kind" value="{{ $k }}" @checked($kind === $k) data-action="markup-cell#sync"><span>{{ $l }}</span></label>
                            @endforeach
                        </div>
                        <div class="fields">
                            <div data-markup-cell-target="rub" class="contents" data-action="input->markup-cell#sync">
                                <x-ui.field name="rub" :id="$sid.'-rub'" :sheet="$sid" label="Рубли, ₽" :value="$rule[1] ?: null" digits/>
                            </div>
                            <div data-markup-cell-target="pct" class="contents" data-action="input->markup-cell#sync">
                                <x-ui.field name="pct" :id="$sid.'-pct'" :sheet="$sid" label="Проценты, %" :value="$rule[2] ? str_replace('.', ',', (string) $rule[2]) : null" inputmode="decimal"/>
                            </div>
                        </div>
                        <div class="segment" data-markup-cell-target="pick">
                            <label><input type="radio" name="pick" value="min" @checked(($rule[3] ?? 'min') === 'min') data-action="markup-cell#sync"><span>Что меньше</span></label>
                            <label><input type="radio" name="pick" value="max" @checked(($rule[3] ?? null) === 'max') data-action="markup-cell#sync"><span>Что больше</span></label>
                        </div>
                        <div class="list">
                            <div class="row justify-between gap-4"><span class="nums">При {{ Money::nums($sample($i)) }} ₽</span><span class="nums" data-markup-cell-target="result"></span></div>
                        </div>
                        <x-ui.sheet-foot>Готово</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endforeach
    @endforeach

    {{-- Окна диапазонов. --}}
    @foreach ($ranges as $i)
        @php $sid = 'b2b-range-'.$i; @endphp
        <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
            <x-ui.sheet :id="$sid" :title="$rangeLabel($i)">
                @if ($i < count($bounds))
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/ranges/{{ $i }}" class="flex flex-col gap-4">
                        @csrf @method('put')
                        <div class="fields">
                            <x-ui.field name="below" :id="$sid.'-below'" :sheet="$sid" label="До, ₽" :value="$bounds[$i]" digits required/>
                        </div>
                        <x-ui.sheet-foot>Готово</x-ui.sheet-foot>
                    </form>
                @else
                    <p class="px-1 text-sm text-ink-muted">Последний диапазон без верхней границы: его «от» — граница предыдущего</p>
                @endif
                @if (count($ranges) > 1)
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/ranges/{{ $i }}" class="mt-2" data-turbo-confirm="Убрать диапазон «{{ $rangeLabel($i) }}»? Надбавки соседнего займут его место" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <x-ui.button variant="ghost" block class="text-danger">Убрать диапазон</x-ui.button>
                    </form>
                @endif
            </x-ui.sheet>
        </div>
    @endforeach

    {{-- Окна клеток условий: «Нет | Есть» и значение. --}}
    @foreach ($terms as $t)
        @foreach ($condRows as $r)
            @php
                $sid = 'b2b-cc-'.$t->id.'-'.$r['key'];
                $isOn = SaveB2bConditions::cell($t, $r['key']) !== null;
                $raw = $r['own'] ? (((array) $t->extras)[(string) $r['own']->id] ?? null) : $t->{$r['key']};
            @endphp
            <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
                <x-ui.sheet :id="$sid" :title="$r['name']">
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/conditions/cell" class="flex flex-col gap-4" data-controller="reveal">
                        @csrf @method('put')
                        <input type="hidden" name="term" value="{{ $t->id }}">
                        <input type="hidden" name="key" value="{{ $r['key'] }}">
                        <p class="-mt-2 px-1 text-sm text-ink-muted">{{ $t->name }}</p>
                        <x-ui.segment name="on" :options="['0' => 'Нет', '1' => 'Есть']" :value="$isOn ? '1' : '0'" pick/>
                        @if ($r['kind'] !== 'check')
                            <div class="fields" data-reveal-target="pane" data-reveal-key="1" @unless ($isOn) hidden @endunless>
                                <x-ui.field name="value" :id="$sid.'-value'" :sheet="$sid" :label="$r['own'] ? 'Сколько' : 'Дней'" :value="is_string($raw) || is_int($raw) ? (string) $raw : null" :inputmode="$r['own'] ? null : 'numeric'"/>
                            </div>
                        @endif
                        <x-ui.sheet-foot>Готово</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endforeach
    @endforeach

    {{-- «+ Условие» и правка своего условия. --}}
    @foreach ([...$conditions, null] as $c)
        @php $sid = $c ? 'b2b-cond-'.$c->id : 'b2b-cond-new'; @endphp
        <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
            <x-ui.sheet :id="$sid" :title="$c?->name ?? 'Новое условие'">
                <form method="post" action="/settings/b2b/{{ $vendor->id }}/conditions{{ $c ? '/'.$c->id : '' }}" class="flex flex-col gap-4" data-controller="reveal">
                    @csrf @if ($c) @method('put') @endif
                    <div class="fields">
                        <x-ui.field name="name" :id="$sid.'-name'" :sheet="$sid" label="Название" :value="$c?->name" placeholder="Документы курьером" required/>
                    </div>
                    @unless ($c)
                        <x-ui.segment name="kind" :options="['check' => 'Галочка', 'value' => 'Со значением']" value="check" pick/>
                        <div class="list" data-reveal-target="pane" data-reveal-key="check">
                            @foreach ($terms as $t)
                                <label class="row row-check"><span class="min-w-0 flex-1">{{ $t->name }}</span><span class="check"><input type="checkbox" name="terms[]" value="{{ $t->id }}"></span></label>
                            @endforeach
                        </div>
                    @endunless
                    <x-ui.sheet-foot>{{ $c ? 'Сохранить' : 'Добавить' }}</x-ui.sheet-foot>
                </form>
                @if ($c)
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/conditions/{{ $c->id }}" class="mt-2" data-turbo-confirm="Удалить условие «{{ $c->name }}»? У вариантов оно пропадёт, у отправленных цен останется" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <x-ui.button variant="ghost" block class="text-danger">Удалить условие</x-ui.button>
                    </form>
                @endif
            </x-ui.sheet>
        </div>
    @endforeach

    {{-- Окна вариантов: название, показ, порядок. --}}
    @foreach ($sheets as $s)
        @php
            $t = $s['term'];
            $sid = $s['id'];
            $mine = old('_sheet') === $sid;
            $first = $t && $terms->first()?->is($t);
        @endphp
        <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
            <x-ui.sheet :id="$sid" :title="$t?->name ?? 'Новый вариант'">
                <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms{{ $t ? '/'.$t->id : '' }}" class="flex flex-col gap-4">
                    @csrf @if ($t) @method('put') @endif
                    <div class="fields">
                        <x-ui.field name="name" :id="$sid.'-name'" :sheet="$sid" label="Название" :value="$t?->name" required/>
                    </div>
                    <x-ui.check name="active" :checked="$t ? $t->active : true" :old="$mine">Показывать страховой</x-ui.check>
                    <x-ui.check name="first" :checked="$first" :old="$mine">По умолчанию, по нему закупочная из писем и СМС</x-ui.check>
                    @if ($mine)
                        @error('active')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                    <x-ui.sheet-foot>{{ $t ? 'Сохранить' : 'Добавить' }}</x-ui.sheet-foot>
                </form>
                @if ($t && $terms->count() > 1)
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms/{{ $t->id }}" class="mt-2" data-turbo-confirm="Удалить вариант «{{ $t->name }}»? У отправленных цен он останется" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <x-ui.button variant="ghost" block class="text-danger">Удалить вариант</x-ui.button>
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
