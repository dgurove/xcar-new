{{-- Строка машины в стопке задач (вариант А макетов, 14.12.2026): фото машины, логотип поставщика перед названием, год серым; ниже — что
     сделать коротко (стопка уже назвала дело) или номер убытка; справа — срок («до 18:00»; просрочено — сколько висит: свежее тёмным,
     дольше трёх суток — красным). Кнопок нет: строка открывает окно рядом (CRM — `Detail`; XCAR Tasks — шторкой страницы CRM).
     `sub` — вторая строка своя (дело менеджера: что сделать), `person` — чьё (имя первым во второй строке).
     Строка пачки (16.12.2026) — машина без задачи (`offer`, `since`: справа сколько она в пачке) или строка выписки (`tx`, окно `b<id>`);
     задача без машины — окном своего счёта (`action.window`, `s<id>`), закупка — её страницей. --}}
@props(['task' => null, 'offer' => null, 'tx' => null, 'since' => null, 'cover' => null, 'crm' => true, 'sub' => null, 'person' => null, 'hidden' => false, 'queue' => null])
@php
    $offer ??= $task?->offer;
    // Ссылки строк — от адреса экрана, без куска пачки (`?batch=` — адрес её фрейма); сколько машин длинной пачки показано (`more`)
    // остаётся: перечитанная страница рисует столько же.
    $with = ['open' => $queue, 'batch' => null];
    if ($task) {
        [$when, $tone] = \App\Http\Tasks\TaskController::when($task);
        $sub ??= \App\Http\Tasks\TaskController::short($task);
    } else {
        [$when, $tone] = [$since ? \App\Http\Tasks\TaskController::span((int) $since->diffInSeconds(now(), true)) : '', ''];
    }
    $year = $offer?->carRecord()->year;
    $window = $offer ? $offer->number : ($tx ? 'b'.$tx->id : ($task->action['window'] ?? null));
    $page = $task->action['href'] ?? null;
    $href = match (true) {
        $crm && $window !== null => \App\Support\Detail::url($window, $with),
        $offer !== null => $offer->crmUrl(),
        $tx !== null => \App\Support\Surface::Crm->url('/settings/bank/statement?peek='.$tx->id),
        $page !== null => $crm ? $page : \App\Support\Surface::Crm->url($page),
        default => null,
    };
    $detail = $crm && $window !== null;
@endphp
@if ($href)
<a href="{{ $href }}" class="row task-car" @if ($detail) data-detail-key="{{ $window }}" data-detail-link data-turbo-frame="detail" data-turbo-prefetch="false" @elseif (! $crm) data-deal-sheet data-turbo="false" @endif data-search-row data-row-drop @if ($hidden) hidden @endif>
@else
<div class="row task-car" @if ($hidden) hidden @endif>
@endif
    @if ($cover)<img src="{{ $cover }}" alt="" class="task-thumb" decoding="async">@elseif ($tx || ! $offer)<span class="task-thumb task-thumb-icon"><x-ui.icon :name="$tx ? 'bank' : ($task?->kind->icon() ?? 'done-circle')" class="size-5"/></span>@else<span class="task-thumb"></span>@endif
    <span class="min-w-0 flex-1">
        @if ($offer)
            <span class="task-car-name">@if ($offer->vendor)<x-vendor.logo :vendor="$offer->vendor"/>@endif<span class="task-car-title">{{ $offer->title() }}</span>@if ($year)<span class="cell-year">{{ $year }}</span>@endif</span>
        @elseif ($tx)
            <span class="task-car-name"><span class="task-car-title">{{ $tx->payerName() ?: 'Плательщик не указан' }}</span></span>
            <span class="task-car-sub"><span class="text-ink">{{ \App\Support\Money::rub((float) $tx->amount) }}</span>@if ($tx->booked_at) {{ $tx->booked_at->format('d.m') }}@endif</span>
        @else
            <span class="task-car-name"><span class="task-car-title">{{ $task->title }}</span></span>
        @endif
        @if ($offer && ($person || $sub || $offer->car?->claim_ref))
            <span class="task-car-sub">@if ($person)<span class="text-ink">{{ $person }}</span> @endif{{ $sub ?: $offer->car?->claim_ref }}</span>
        @endif
    </span>
    @if ($when !== '')<span class="task-when nums {{ $tone }}">{{ $when }}</span>@endif
@if ($href)
</a>
@else
</div>
@endif
