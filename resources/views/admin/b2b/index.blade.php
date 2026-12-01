{{-- «Настройки → B2B» (01.12.2026, `Admin\B2bController`): страховые, у которых есть условия или свои сотрудники на b2b.xcar.ru,
     строками — логотип, имя, сколько условий и сотрудников, последний вход; первая строка — «Подключить» (шторка с вендорами). --}}
@php
    use App\Support\Ago;
    use App\Support\Plural;
@endphp
<x-ui.cabinet title="B2B">
    <div class="list">
        @if ($others->isNotEmpty())
            <div data-controller="sheet">
                <x-ui.sheet-row>
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-white"><x-ui.icon name="plus" class="size-4"/></span>
                    <span class="min-w-0 flex-1 text-accent-text">Подключить</span>
                </x-ui.sheet-row>
                <x-ui.sheet id="b2b-connect" title="Подключить к b2b.xcar.ru">
                    <form method="post" action="/settings/b2b" class="flex flex-col gap-4">
                        @csrf
                        <div class="list">
                            @foreach ($others as $v)
                                <label class="row row-check"><span class="min-w-0 flex-1"><x-vendor.name :vendor="$v"/></span><span class="check"><input type="radio" name="vendor_id" value="{{ $v->id }}" required></span></label>
                            @endforeach
                        </div>
                        <x-ui.sheet-foot>Подключить</x-ui.sheet-foot>
                    </form>
                </x-ui.sheet>
            </div>
        @endif
        @forelse ($vendors as $vendor)
            @php
                $n = (int) ($terms[$vendor->id] ?? 0);
                $p = $people[$vendor->id] ?? null;
                $m = (int) ($p->n ?? 0);
            @endphp
            <a href="/settings/b2b/{{ $vendor->id }}" class="row">
                <x-vendor.logo :vendor="$vendor" class="size-9"/>
                <div class="min-w-0 flex-1">
                    <div class="truncate">{{ $vendor->name }}</div>
                    <div class="row-sub">{{ $n }} {{ Plural::of($n, ['условие', 'условия', 'условий']) }}, {{ $m ? $m.' '.Plural::of($m, ['сотрудник', 'сотрудника', 'сотрудников']) : 'сотрудников нет' }}</div>
                </div>
                @if ($p?->seen)<span class="shrink-0 text-sm text-ink-muted">{{ Ago::html(\Illuminate\Support\Carbon::parse($p->seen)) }}</span>@endif
                <x-ui.chevron/>
            </a>
        @empty
            <x-ui.empty line>Страховые ещё не подключены</x-ui.empty>
        @endforelse
    </div>
</x-ui.cabinet>
