{{-- «Кто что делает» (13.12.2026, `TaskOwnerController`): виды задач группами по ходу работы — справа кто делает и срок; нажатие —
     шторка: один человек (27.12.2026, до того галками — несколько), срок, «Срочное» (пуш сразу). У писем, ответов и документов поставщику —
     исключения по поставщику строками ниже (Альфа и Т-Страхование — Андрей). Первая строка — «Всё нераспределённое»: шаг без
     исполнителя и вид без людей. --}}
@php
    $norms = collect(\App\Tasks\Kind::NORMS)->mapWithKeys(fn ($n) => [$n => \App\Tasks\Kind::normLabel($n === 'none' ? null : $n)])->all();
    $row = fn (string $kind, ?int $vendor = null) => $rows->first(fn ($r) => $r->kind === $kind && (int) $r->vendor_id === (int) $vendor);
    $people = fn ($r) => collect($r?->user_ids ?? [])->map(fn ($id) => $byId[$id] ?? null)->filter()->values();
@endphp
<x-ui.cabinet title="Кто что делает">
    @php
        $sections = ['' => [\App\Tasks\Kind::FALLBACK]] + collect($groups)->map(fn ($kinds) => array_map(fn ($k) => $k->value, $kinds))->all();
    @endphp
    @foreach ($sections as $head => $kinds)
        <div>
            @if ($head !== '')<div class="list-head">{{ $head }}</div>@endif
            <div class="list">
                @foreach ($kinds as $key)
                    @php
                        $kind = \App\Tasks\Kind::tryFrom($key);
                        $r = $row($key);
                        $who = $people($r);
                        $norm = $kind ? ($r?->norm ?? $kind->norm() ?? 'none') : null;
                        $urgent = $kind ? ($r?->urgent ?? $kind->urgent()) : false;
                        $label = $kind?->label() ?? 'Всё нераспределённое';
                        $exceptions = $rows->filter(fn ($x) => $x->kind === $key && $x->vendor_id);
                    @endphp
                    <div data-controller="sheet" class="contents">
                        <x-ui.sheet-row>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate">{{ $label }}</span>
                                @if ($kind)<span class="block text-sm text-ink-muted">{{ $kind->quiet() ? 'тихо, без срока' : \App\Tasks\Kind::normLabel($norm === 'none' ? null : $norm) }}@if ($urgent), срочное@endif{{ "" }}@if ($kind === \App\Tasks\Kind::BatchPurchase), и все дела по Каркаде@endif</span>@endif
                            </span>
                            @if ($who->isEmpty())
                                <span class="shrink-0 text-sm text-ink-muted">{{ $kind ? 'всё нераспределённое' : 'никто' }}</span>
                            @else
                                <span class="flex shrink-0 gap-1" title="{{ $who->pluck('name')->implode(', ') }}">@foreach ($who->take(3) as $u)<x-ui.avatar :user="$u" :size="26"/>@endforeach</span>
                            @endif
                            <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                        </x-ui.sheet-row>
                        <x-ui.sheet :id="'task-owner-'.$key" :title="$label">
                            <form method="post" action="/settings/tasks/{{ $key }}" class="flex flex-col gap-4">
                                @csrf @method('put')
                                <input type="hidden" name="users[]" value="">
                                <x-task.people :staff="$staff" :value="$r?->user_ids ?? []" :none="$kind ? 'Всё нераспределённое' : null"/>
                                @if ($kind && ! $kind->quiet())
                                    <div class="fields">
                                        <x-ui.field name="norm" label="Срок" :options="$norms" :value="$norm"/>
                                    </div>
                                    <label class="check"><input type="hidden" name="urgent" value="0"><input type="checkbox" name="urgent" value="1" @checked($urgent)><span>Срочное: пуш сразу</span></label>
                                @endif
                                <x-ui.sheet-foot>Сохранить</x-ui.sheet-foot>
                            </form>
                        </x-ui.sheet>
                    </div>
                    @foreach ($exceptions as $x)
                        @php $xw = $people($x); $vendor = $vendors->firstWhere('id', $x->vendor_id); @endphp
                        <div data-controller="sheet" class="contents">
                            <x-ui.sheet-row>
                                <span class="min-w-0 flex-1 truncate pl-4 text-ink-muted">{{ $vendor?->name }}</span>
                                <span class="flex shrink-0 gap-1" title="{{ $xw->pluck('name')->implode(', ') }}">@foreach ($xw->take(3) as $u)<x-ui.avatar :user="$u" :size="26"/>@endforeach</span>
                                <x-ui.icon name="next" class="size-4 shrink-0 text-ink-dim"/>
                            </x-ui.sheet-row>
                            <x-ui.sheet :id="'task-owner-'.$key.'-'.$x->vendor_id" :title="$label.', '.$vendor?->name">
                                <form method="post" action="/settings/tasks/{{ $key }}" class="flex flex-col gap-4">
                                    @csrf @method('put')
                                    <input type="hidden" name="vendor_id" value="{{ $x->vendor_id }}">
                                    <input type="hidden" name="users[]" value="">
                                    <x-task.people :staff="$staff" :value="$x->user_ids ?? []"/>
                                    <div class="flex gap-2">
                                        <button type="submit" class="btn btn-accent min-w-0 flex-1">Сохранить</button>
                                        <button type="submit" name="remove" value="1" class="btn btn-quiet">Снять исключение</button>
                                    </div>
                                </form>
                            </x-ui.sheet>
                        </div>
                    @endforeach
                    @if (in_array($key, ['letter', 'reply', 'docs'], true))
                        <div data-controller="sheet" class="contents">
                            <x-ui.sheet-row><span class="min-w-0 flex-1 truncate pl-4 text-accent-text">+ Исключение по поставщику</span></x-ui.sheet-row>
                            <x-ui.sheet :id="'task-owner-'.$key.'-new'" :title="$label.': исключение'">
                                <form method="post" action="/settings/tasks/{{ $key }}" class="flex flex-col gap-4">
                                    @csrf @method('put')
                                    <div class="fields">
                                        <x-ui.field name="vendor_id" label="Поставщик" :options="$vendors->pluck('name', 'id')->all()" required/>
                                    </div>
                                    <input type="hidden" name="users[]" value="">
                                    <x-task.people :staff="$staff"/>
                                    <x-ui.sheet-foot>Добавить</x-ui.sheet-foot>
                                </form>
                            </x-ui.sheet>
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
    @endforeach
</x-ui.cabinet>
