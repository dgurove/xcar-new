{{-- Страховая в «Настройках → B2B» (01.12.2026, `Admin\B2bController::show`). С 04.12.2026 у каждого варианта свои диапазоны
     и свой перечень условий (начальник: «как на телефоне — у каждого сценария свой набор диапазонов», «свой перечень условий», «у
     каждого крестик»; у «Отказных» диапазонов нет — одна строка «Любая оценка»). Один вид на телефоне и ПК (владелец: «как на
     телефоне»): сверху варианты сегментом (один — без сегмента, выбор в адресе `?v=`), ниже у выбранного «Наценка» по его
     диапазонам (`SaveB2bMatrix`: рубли, проценты, оба с «что меньше / больше», минусом — скидка к оценочной), «Условия» — только
     то, что у него есть (`SaveB2bConditions::rows`), и «Вариант». Диапазон — одно окно (границы, надбавка, «Убрать»), «×» сразу за
     названием; условие — своё окно; «+ …» последней строкой списка. Ниже — сотрудники страховой: свои логины, «Новый пароль»,
     закрыть вход. --}}
@php
    use App\Offers\Pricing;
    use App\Support\Ago;
    use App\Support\Money;
    use App\Vendors\Actions\SaveB2bConditions;
    use App\Vendors\Actions\SaveB2bMatrix;
    $cur = $terms->firstWhere('id', (int) request('v')) ?? $terms->first();
    $base = '/settings/b2b/'.$vendor->id.($cur ? '/terms/'.$cur->id : '');
    $bounds = $cur ? SaveB2bMatrix::bounds($cur) : [];
    $ranges = range(0, count($bounds));
    $rangeLabel = fn (int $i) => SaveB2bMatrix::rangeLabel($bounds, $i);
    $conds = $cur ? SaveB2bConditions::rows($cur) : [];
    $default = \App\Vendors\B2bTerm::pick($terms);
    $missing = $cur ? SaveB2bConditions::missing($cur) : [];
    // Пример суммы в окне надбавки — оценка внутри диапазона, круглая.
    $sample = function (int $i) use ($bounds) {
        $from = $bounds[$i - 1] ?? 0;
        $to = $bounds[$i] ?? null;
        $v = $to ? ($from ? ($from + $to) / 2 : $to * 0.8) : ($from ? $from * 1.5 : 1_000_000);

        return (int) (round($v / 10_000) * 10_000);
    };
    $sheets = collect([$cur])->filter()->map(fn ($t) => ['id' => 'b2b-term-'.$t->id, 'term' => $t])->push(['id' => 'b2b-term-new', 'term' => null]);
    // «×» сразу за названием (01.12.2026, владелец: «непонятно как удалять условия и убирать диапазоны»).
    $x = fn (string $action, string $confirm) => '<form method="post" action="'.e($action).'" class="b2b-x-form" data-turbo-confirm="'.e($confirm).'" data-turbo-confirm-danger>'
        .csrf_field().method_field('delete').'<button class="b2b-x" aria-label="Убрать" data-turbo-confirm-danger>×</button></form>';
    $dropAsk = fn (int $i) => 'Убрать диапазон «'.$rangeLabel($i).'»? Надбавка соседнего займёт его место';
    $open = fn (string $sid) => 'data-controller="emit" data-action="emit#send" data-emit-event-param="'.$sid.':open"';
@endphp
<x-ui.cabinet :title="$vendor->name" :back="['B2B', '/settings/b2b']" :phone-heading="false">
    <div class="b2b-block">
        <div class="b2b-head">
            <x-vendor.logo :vendor="$vendor" class="size-7"/>
            <h1 class="min-w-0 flex-1 truncate text-xl leading-tight">{{ $vendor->name }}</h1>
            <button type="button" class="b2b-add" {!! $open('b2b-term-new') !!}>+ Вариант</button>
        </div>
        @error('value')<p class="field-error mb-2">{{ $message }}</p>@enderror
        @error('name')<p class="field-error mb-2">{{ $message }}</p>@enderror

        @if ($cur)
        <div class="b2b-variant">
            @if ($terms->count() > 1)
                <nav class="segment b2b-seg" aria-label="Варианты" data-controller="b2b-order" data-action="scroll->b2b-order#edges">
                    @foreach ($terms as $t)
                        <a href="?v={{ $t->id }}" data-turbo-action="replace" @if ($t->is($cur)) aria-current="true" @endif>{{ $t->name }}</a>
                    @endforeach
                </nav>
            @endif
            <h3 class="b2b-gh">Наценка</h3>
            <div class="list">
                @foreach ($ranges as $i)
                    <div class="row b2b-prow">
                        <span class="b2b-name"><button type="button" {!! $open('b2b-cell-'.$i) !!}>{{ $rangeLabel($i) }}</button>@if (count($ranges) > 1){!! $x($base.'/ranges/'.$i, $dropAsk($i)) !!}@endif</span>
                        <button type="button" class="b2b-pval nums" {!! $open('b2b-cell-'.$i) !!}>
                            <span>{{ Pricing::stepLabel($cur->rules()[$i] ?? [null, 0, 0]) }}</span><x-ui.chevron/>
                        </button>
                    </div>
                @endforeach
                <div class="row b2b-prow"><form method="post" action="{{ $base }}/ranges" class="contents">@csrf<button class="b2b-add">+ Диапазон</button></form></div>
            </div>
            <h3 class="b2b-gh">Условия</h3>
            <div class="list">
                @foreach ($conds as $r)
                    <div class="row b2b-prow">
                        <span class="b2b-name">
                            @if ($r['kind'] === 'check')
                                <span>{{ $r['name'] }}</span>
                            @else
                                <button type="button" {!! $open('b2b-cc-'.$r['key']) !!}>{{ $r['name'] }}</button>
                            @endif
                            {!! $x($base.'/conditions/'.$r['key'], 'Убрать условие «'.$r['name'].'» у варианта «'.$cur->name.'»?') !!}
                        </span>
                        @if ($r['kind'] === 'check')
                            <span class="b2b-pval"><span class="b2b-yes">✓</span></span>
                        @else
                            <button type="button" class="b2b-pval" {!! $open('b2b-cc-'.$r['key']) !!}>
                                <span @class(['b2b-yes' => $r['value'] === null])>{{ $r['value'] ?? '✓' }}</span><x-ui.chevron/>
                            </button>
                        @endif
                    </div>
                @endforeach
                <div class="row b2b-prow"><button type="button" class="b2b-add" {!! $open('b2b-cond-new') !!}>+ Условие</button></div>
            </div>
            <h3 class="b2b-gh">Вариант</h3>
            <div class="list">
                <button type="button" class="row b2b-prow text-left" {!! $open('b2b-term-'.$cur->id) !!}>
                    <span class="b2b-name"><span>Название</span></span>
                    <span class="b2b-pval"><span>{{ $cur->name }}@unless ($cur->active)<span class="text-ink-muted">, скрыт</span>@endunless</span><x-ui.chevron/></span>
                </button>
                @if ($terms->count() > 1)
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms/{{ $cur->id }}" class="contents" data-turbo-confirm="Удалить вариант «{{ $cur->name }}»? У отправленных цен он останется" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <button class="row b2b-prow text-left text-danger">Удалить вариант</button>
                    </form>
                @endif
            </div>
        </div>

        {{-- Окно диапазона (04.12.2026, начальник: «сам диапазон чтобы настраивался», «удаление и внутри»): границы «От» / «До» (от —
             «до» соседа слева), «Плюс | Минус» (минус — скидка к оценочной, «Отказные»), «Рубли | Проценты | Оба»; «Убрать» — в заголовке. --}}
        @foreach ($ranges as $i)
            @php
                $sid = 'b2b-cell-'.$i;
                $rule = $cur->rules()[$i] ?? [null, 0, 0];
                $kind = ($rule[3] ?? null) ? 'both' : ($rule[2] ? 'pct' : 'rub');
                $minus = $rule[1] < 0 || $rule[2] < 0;
                $from = $i > 0 ? $bounds[$i - 1] : null;
                $to = $bounds[$i] ?? null;
            @endphp
            <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
                <x-ui.sheet :id="$sid" :title="$cur->name.', '.$rangeLabel($i)">
                    @if (count($ranges) > 1)
                        <x-slot:tools>
                            <button type="submit" form="{{ $sid }}-drop" class="b2b-drop" data-turbo-confirm-danger>Убрать</button>
                        </x-slot:tools>
                    @endif
                    <form method="post" action="{{ $base }}/cells" class="flex flex-col gap-4" data-controller="markup-cell" data-markup-cell-sample-value="{{ $sample($i) }}">
                        @csrf @method('put')
                        <input type="hidden" name="range" value="{{ $i }}">
                        @if ($bounds)
                            <div class="fields" data-action="input->markup-cell#sync">
                                @if ($from !== null)
                                    <x-ui.field name="from" :id="$sid.'-from'" :sheet="$sid" label="От, ₽" :value="Money::nums($from)" digits required data-markup-cell-target="from"/>
                                @endif
                                @if ($to !== null)
                                    <x-ui.field name="to" :id="$sid.'-to'" :sheet="$sid" label="До, ₽" :value="Money::nums($to)" digits required data-markup-cell-target="to"/>
                                @endif
                            </div>
                        @endif
                        <div class="segment">
                            <label><input type="radio" name="sign" value="plus" @checked(! $minus) data-action="markup-cell#sync"><span>Плюс</span></label>
                            <label><input type="radio" name="sign" value="minus" @checked($minus) data-action="markup-cell#sync"><span>Минус</span></label>
                        </div>
                        <div class="segment">
                            @foreach (['rub' => 'Рубли', 'pct' => 'Проценты', 'both' => 'Оба'] as $k => $l)
                                <label><input type="radio" name="kind" value="{{ $k }}" @checked($kind === $k) data-action="markup-cell#sync"><span>{{ $l }}</span></label>
                            @endforeach
                        </div>
                        <div class="fields">
                            <div data-markup-cell-target="rub" class="contents" data-action="input->markup-cell#sync">
                                <x-ui.field name="rub" :id="$sid.'-rub'" :sheet="$sid" label="Рубли, ₽" :value="$rule[1] ? Money::nums(abs($rule[1])) : null" digits/>
                            </div>
                            <div data-markup-cell-target="pct" class="contents" data-action="input->markup-cell#sync">
                                <x-ui.field name="pct" :id="$sid.'-pct'" :sheet="$sid" label="Проценты, %" :value="$rule[2] ? str_replace('.', ',', (string) abs($rule[2])) : null" inputmode="decimal"/>
                            </div>
                        </div>
                        <div class="segment" data-markup-cell-target="pick">
                            <label><input type="radio" name="pick" value="min" @checked(($rule[3] ?? 'min') === 'min') data-action="markup-cell#sync"><span>Что меньше</span></label>
                            <label><input type="radio" name="pick" value="max" @checked(($rule[3] ?? null) === 'max') data-action="markup-cell#sync"><span>Что больше</span></label>
                        </div>
                        <div class="list">
                            <div class="row justify-between gap-4"><span class="nums">При <span data-markup-cell-target="sample">{{ Money::nums($sample($i)) }}</span> ₽</span><span class="nums" data-markup-cell-target="result"></span></div>
                        </div>
                        <x-ui.sheet-foot>Готово</x-ui.sheet-foot>
                    </form>
                    @if (count($ranges) > 1)
                        <form id="{{ $sid }}-drop" method="post" action="{{ $base }}/ranges/{{ $i }}" hidden data-turbo-confirm="{{ $dropAsk($i) }}" data-action="turbo:submit-start->sheet#close">
                            @csrf @method('delete')
                        </form>
                    @endif
                </x-ui.sheet>
            </div>
        @endforeach

        {{-- Окна условий варианта: дни встроенного, название и значение своего. --}}
        @foreach ($conds as $r)
            @continue($r['kind'] === 'check')
            @php $sid = 'b2b-cc-'.$r['key']; @endphp
            <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
                <x-ui.sheet :id="$sid" :title="$r['name']">
                    <form method="post" action="{{ $base }}/conditions/{{ $r['key'] }}" class="flex flex-col gap-4">
                        @csrf @method('put')
                        <div class="fields">
                            @if ($r['kind'] === 'own')
                                <x-ui.field name="name" :id="$sid.'-name'" :sheet="$sid" label="Название" :value="$r['name']" required/>
                                <x-ui.field name="value" :id="$sid.'-value'" :sheet="$sid" label="Значение" :value="$r['raw']" placeholder="необязательно"/>
                            @else
                                <x-ui.field name="value" :id="$sid.'-value'" :sheet="$sid" label="Дней" :value="(string) $r['raw']" inputmode="numeric" required/>
                            @endif
                        </div>
                        <x-ui.sheet-foot>Готово</x-ui.sheet-foot>
                    </form>
                    <form method="post" action="{{ $base }}/conditions/{{ $r['key'] }}" class="mt-2" data-turbo-confirm="Убрать условие «{{ $r['name'] }}» у варианта «{{ $cur->name }}»?" data-turbo-confirm-danger>
                        @csrf @method('delete')
                        <x-ui.button variant="ghost" block class="text-danger">Убрать условие</x-ui.button>
                    </form>
                </x-ui.sheet>
            </div>
        @endforeach

        {{-- «+ Условие»: встроенные, которых нет, и «Своё» — только этому варианту. --}}
        <div class="contents" data-controller="sheet" data-action="b2b-cond-new:open@window->sheet#open">
            <x-ui.sheet id="b2b-cond-new" :title="'Условие, '.$cur->name">
                <form method="post" action="{{ $base }}/conditions" class="flex flex-col gap-4" data-controller="reveal">
                    @csrf
                    <div class="list">
                        @foreach ($missing as $key => [$name, $kind])
                            <label class="row row-check"><span class="min-w-0 flex-1">{{ $name }}</span><span class="check"><input type="radio" name="key" value="{{ $key }}" data-action="reveal#pick" @checked($loop->first) required></span></label>
                        @endforeach
                        <label class="row row-check"><span class="min-w-0 flex-1">Своё</span><span class="check"><input type="radio" name="key" value="own" data-action="reveal#pick" @checked(! $missing) required></span></label>
                    </div>
                    @php $dayKeys = implode(' ', array_keys(array_filter($missing, fn ($b) => $b[1] !== 'check'))); @endphp
                    @if ($dayKeys !== '')
                        <div class="fields" data-reveal-target="pane" data-reveal-key="{{ $dayKeys }}" hidden>
                            <x-ui.field name="value" id="b2b-cond-new-days" sheet="b2b-cond-new" label="Дней" inputmode="numeric"/>
                        </div>
                    @endif
                    <div class="fields" data-reveal-target="pane" data-reveal-key="own" @if ($missing) hidden @endif>
                        <x-ui.field name="name" id="b2b-cond-new-name" sheet="b2b-cond-new" label="Название" placeholder="Документы курьером"/>
                        <x-ui.field name="value" id="b2b-cond-new-value" sheet="b2b-cond-new" label="Значение" placeholder="необязательно"/>
                    </div>
                    <x-ui.sheet-foot>Добавить</x-ui.sheet-foot>
                </form>
            </x-ui.sheet>
        </div>
        @endif

        {{-- Окна вариантов: название, показ, «По умолчанию» (своя отметка, `B2bTerm::pick`), порядок. --}}
        @foreach ($sheets as $s)
            @php
                $t = $s['term'];
                $sid = $s['id'];
                $mine = old('_sheet') === $sid;
                $first = $t && $t->is($default);
                $at = $t ? $terms->search(fn ($x) => $x->is($t)) : false;
            @endphp
            <div class="contents" data-controller="sheet" data-action="{{ $sid }}:open@window->sheet#open">
                <x-ui.sheet :id="$sid" :title="$t?->name ?? 'Новый вариант'" :open="session('b2b-open') === $sid">
                    <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms{{ $t ? '/'.$t->id : '' }}" class="flex flex-col gap-4">
                        @csrf @if ($t) @method('put') @endif
                        <div class="fields">
                            <x-ui.field name="name" :id="$sid.'-name'" :sheet="$sid" label="Название" :value="$t?->name" required/>
                        </div>
                        <x-ui.check name="active" :checked="$t ? $t->active : true" :old="$mine">Показывать страховой</x-ui.check>
                        <x-ui.check name="first" :checked="$first" :old="$mine">По умолчанию, по нему закупочная из писем и СМС</x-ui.check>
                        @if ($mine)
                            @error('active')<p class="field-error">{{ $message }}</p>@enderror
                            @error('first')<p class="field-error">{{ $message }}</p>@enderror
                        @endif
                        @if ($t && $terms->count() > 1)
                            {{-- Порядок для показа (04.12.2026, начальник; владелец выбрал макет Б): «‹» / «›» по краям, между ними варианты
                                 в их порядке с этим подсвеченным; не помещаются — листаются в своей капсуле, края гаснут (`b2b_order_controller`). --}}
                            <div class="b2b-order-row">
                                <button type="submit" form="{{ $sid }}-left" class="b2b-order-step" aria-label="Левее" @disabled($at === 0)><x-ui.icon name="chevron-left" class="size-4"/></button>
                                <div class="b2b-order" data-controller="b2b-order" data-action="scroll->b2b-order#edges">
                                    @foreach ($terms as $o)
                                        <span @class(['b2b-order-item', 'is-current' => $o->is($t)])>{{ $o->name }}</span>
                                    @endforeach
                                </div>
                                <button type="submit" form="{{ $sid }}-right" class="b2b-order-step" aria-label="Правее" @disabled($at === $terms->count() - 1)><x-ui.icon name="chevron-right" class="size-4"/></button>
                            </div>
                        @endif
                        <x-ui.sheet-foot>{{ $t ? 'Сохранить' : 'Добавить' }}</x-ui.sheet-foot>
                    </form>
                    @if ($t && $terms->count() > 1)
                        @foreach (['left', 'right'] as $dir)
                            <form id="{{ $sid }}-{{ $dir }}" method="post" action="/settings/b2b/{{ $vendor->id }}/terms/{{ $t->id }}/move" hidden data-sheet-clean>
                                @csrf <input type="hidden" name="dir" value="{{ $dir }}">
                            </form>
                        @endforeach
                    @endif
                    @if ($t && $terms->count() > 1)
                        <form method="post" action="/settings/b2b/{{ $vendor->id }}/terms/{{ $t->id }}" class="mt-2" data-turbo-confirm="Удалить вариант «{{ $t->name }}»? У отправленных цен он останется" data-turbo-confirm-danger>
                            @csrf @method('delete')
                            <x-ui.button variant="ghost" block class="text-danger">Удалить вариант</x-ui.button>
                        </form>
                    @endif
                </x-ui.sheet>
            </div>
        @endforeach

    {{-- Сотрудники — в том же блоке, что таблица: одна ширина (владелец: «какой смысл блоки разной ширины»). --}}
    <h2 class="list-head mt-6">Сотрудники</h2>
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
    </div>
</x-ui.cabinet>
