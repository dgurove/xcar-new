{{-- «Настройки → Напоминания поставщикам» (01.12.2026, `Admin\SupplierNudgeController`, `Offers\SupplierNudge`): по правилу —
     строки настроек (нажатие — шторка правила), числа и последние напоминания; `?log=` — все напоминания правила страницами. --}}
@php
    use App\Offers\SupplierNudge;
    use App\Support\Ago;
    use App\Support\Plural;
    $days = fn (int $n) => $n.' '.Plural::of($n, ['день', 'дня', 'дней']);
    $times = fn (int $n) => $n.' '.Plural::of($n, ['раз', 'раза', 'раз']);
@endphp
<x-ui.cabinet title="Напоминания поставщикам">
    @if ($log)
        <a href="/settings/nudges" class="mb-4 inline-flex items-center gap-1 text-sm text-ink-muted"><x-ui.icon name="back" class="size-4"/>Напоминания поставщикам</a>
        <h2 class="list-head">{{ SupplierNudge::TITLES[request('log')] }} <span class="nums font-normal text-ink-muted">{{ $log->total() }}</span></h2>
        @if ($log->isEmpty())
            <x-ui.empty line>Напоминаний не было</x-ui.empty>
        @else
            <div class="list">
                @foreach ($log as $n)@include('admin.nudges.row', ['n' => $n])@endforeach
            </div>
            <x-ui.pager :of="$log"/>
        @endif
    @else
        @foreach ($kinds as $kind => $k)
            @php
                $rule = $k['rule'];
                $template = SupplierNudge::template($kind);
                $except = collect($rule['except']);
                $whom = $except->isEmpty() ? 'всем' : ($vendors->count() - $except->count() === 0 ? 'никому'
                    : 'всем, кроме '.$vendors->whereIn('id', $except->all())->pluck('name')->implode(', '));
            @endphp
            <section @class(['mt-8' => ! $loop->first]) data-controller="sheet">
                <h2 class="list-head">{{ SupplierNudge::TITLES[$kind] }}@unless ($rule['on'])<span class="ml-auto text-sm font-normal text-ink-muted">выключено</span>@endunless</h2>
                <div class="list">
                    <x-ui.sheet-row>
                        <span class="min-w-0 flex-1">
                            <span class="block">{{ $rule['on'] ? 'Напоминаем само' : 'Само не напоминаем' }}</span>
                            <span class="row-sub">{{ $rule['first'] === 1 ? 'на следующий рабочий день' : 'через '.$days($rule['first']).' молчания' }},
                                {{ $rule['repeat'] === 1 ? 'повтор каждый рабочий день' : 'повтор раз в '.$days($rule['repeat']) }},
                                {{ $rule['max'] ? 'не больше '.$times($rule['max']) : 'пока не ответят' }}</span>
                        </span>
                        <x-ui.chevron/>
                    </x-ui.sheet-row>
                    <x-ui.sheet-row>
                        <span class="min-w-0 flex-1">
                            <span class="block">Кому</span>
                            <span class="row-sub">{{ $whom }}{{ $rule['cap'] ? ', не больше '.$rule['cap'].' в день одному' : '' }}</span>
                        </span>
                        <x-ui.chevron/>
                    </x-ui.sheet-row>
                    @if ($template)
                        <a href="/settings/templates/{{ $template->id }}" class="row">
                            <span class="min-w-0 flex-1"><span class="block">Письмо</span><span class="row-sub truncate">{{ $template->name }}</span></span>
                            <x-ui.chevron/>
                        </a>
                    @else
                        <div class="row">
                            <span class="min-w-0 flex-1"><span class="block">Письмо</span><span class="row-sub">«Дублирую» и текст нашего письма шага, ответом в его ветку</span></span>
                        </div>
                    @endif
                </div>

                <div class="list mt-3">
                    <div class="row justify-between gap-4"><span>Ждут ответа</span><span class="nums">{{ $k['waiting'] }}</span></div>
                    <div class="row justify-between gap-4"><span>Напомним в 12:00</span><span class="nums">{{ $k['due'] }}</span></div>
                    <div class="row justify-between gap-4"><span>Напомнили за 30 дней</span><span class="nums">{{ $k['sent'] }}</span></div>
                    <div class="row justify-between gap-4"><span>Ответили после напоминания</span><span class="nums">{{ $k['answered'] }}@if ($k['sent']) <span class="text-ink-muted">из {{ $k['sent'] }}</span>@endif</span></div>
                </div>

                @if ($k['recent']->isNotEmpty())
                    <h3 class="list-head mt-3 text-base">Последние</h3>
                    <div class="list">
                        @foreach ($k['recent'] as $n)@include('admin.nudges.row', ['n' => $n])@endforeach
                        <a href="/settings/nudges?log={{ $kind }}" class="row"><span class="flex-1">Все напоминания</span><x-ui.chevron/></a>
                    </div>
                @endif

                <x-ui.sheet :id="'nudge-'.$kind" :title="SupplierNudge::TITLES[$kind]">
                    <form data-ready method="post" action="/settings/nudges/{{ $kind }}" class="flex flex-col gap-4">
                        @csrf @method('put')
                        <x-ui.check name="on" :checked="$rule['on']" :old="false">Напоминать само по рабочим дням в 12:00</x-ui.check>
                        <div class="fields">
                            <x-ui.field name="first" :id="'nudge-'.$kind.'-first'" label="Первое через, дней" :value="$rule['first']" inputmode="numeric" required/>
                            <x-ui.field name="repeat" :id="'nudge-'.$kind.'-repeat'" label="Повтор через, дней" :value="$rule['repeat']" inputmode="numeric" required/>
                            <x-ui.field name="max" :id="'nudge-'.$kind.'-max'" label="Не больше, раз" :value="$rule['max']" inputmode="numeric" required/>
                            <x-ui.field name="cap" :id="'nudge-'.$kind.'-cap'" label="В день одному" :value="$rule['cap']" inputmode="numeric" required/>
                        </div>
                        <p class="-mt-2 px-1 text-sm text-ink-muted">Повтор через 1 день значит каждый рабочий день. Ноль в «Не больше» и «В день одному» значит без ограничения</p>
                        <h3 class="list-head text-base">Кому напоминать</h3>
                        <div class="list">
                            @foreach ($vendors as $v)
                                <label class="row row-check"><span class="min-w-0 flex-1">{{ $v->name }}</span><span class="check"><input type="checkbox" name="vendors[]" value="{{ $v->id }}" @checked(! $except->contains($v->id))></span></label>
                            @endforeach
                        </div>
                        <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </section>
        @endforeach
    @endif
</x-ui.cabinet>
