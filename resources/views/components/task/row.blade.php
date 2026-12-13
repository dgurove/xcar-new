{{-- Строка задачи (13.12.2026): что сделать глаголом, ниже — машина с логотипом поставщика и номером убытка; справа — срок («до 18:00»,
     просрочено — когда вышел, красным) и, если делают несколько или это не своя задача, — аватары. Кнопок в строке нет: строка
     открывает окно машины (в CRM — рядом, `Detail`; в XCAR Tasks — шторкой страницы CRM), пачка — свою вкладку, поручение без
     машины — свою шторку. `who` — показывать исполнителей (не «Мои»). --}}
@props(['task', 'crm' => true, 'who' => false, 'person' => false])
@php
    $offer = $task->offer;
    $late = ! $task->quiet && ! $task->done_at && $task->late();
    $due = $task->done_at ? null : ($task->quiet ? null : \App\Http\Tasks\TaskController::due($task->due_at));
    $users = $task->users;
    // person — дело менеджера («Менеджеры»): чьё — именем во второй строке, аватара справа нет.
    $avatars = ! $person && ($who || $users->count() > 1);
    $batch = (bool) ($task->action['batch'] ?? false);
    $car = $offer?->title();
    $year = $offer?->carRecord()->year;
@endphp
@php
    // Куда ведёт строка: машина — окно (CRM) или шторка страницы CRM (XCAR Tasks); пачка — вкладка; поручение без машины — шторка.
    $href = match (true) {
        (bool) $offer => $crm ? \App\Support\Detail::url($offer->number) : $offer->crmUrl(),
        $batch => $crm ? $task->action['href'] : \App\Support\Surface::Crm->url($task->action['href']),
        default => null,
    };
    $link = match (true) {
        $offer && $crm => 'data-detail-key="'.e($offer->number).'" data-detail-link data-turbo-frame="detail" data-turbo-prefetch="false"',
        $href && ! $crm => 'data-deal-sheet data-turbo="false"',
        default => '',
    };
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class(['row task-row', 'is-done' => $task->done_at]) }} {!! $link !!} data-search-row data-row-drop>
@else
    <button type="button" {{ $attributes->class(['row task-row text-left', 'is-done' => $task->done_at]) }} data-controller="emit" data-action="emit#send" data-emit-event-param="task-{{ $task->id }}:open" data-search-row>
@endif
    <span class="min-w-0 flex-1">
        <span class="task-title">{{ $task->title }}</span>
        @if ($offer)
            <span class="row-sub task-car">@if ($person && $users->isNotEmpty())<span class="text-ink">{{ $users->first()->name }}</span>@endif<span class="row-title">{{ $car }}@if ($year) <span class="cell-year">{{ $year }}</span>@endif</span>@unless ($person)<x-vendor.ref :vendor="$offer->vendor" :ref="$offer->car?->claim_ref"/>@endunless</span>
        @elseif ($task->isManual() && $task->author)
            <span class="row-sub"><span>поручил {{ $task->author->name }}</span></span>
        @endif
        @if ($task->done_at && $task->isManual())
            <span class="row-sub"><span>{{ $task->outcome === \App\Tasks\Task::CANCELLED ? 'отменено' : 'выполнено' }} <span class="nums">{!! \App\Support\Ago::html($task->done_at, true, words: false) !!}</span></span></span>
        @endif
    </span>
    @if ($due || $avatars)
        <span class="task-end">
            @if ($due)<span @class(['nums', 'text-danger' => $late, 'text-ink-muted' => ! $late])>{{ $due }}</span>@endif
            @if ($avatars && $users->isNotEmpty())
                <span class="task-people" title="{{ $users->pluck('name')->implode(', ') }}">@foreach ($users->take(3) as $u)<x-ui.avatar :user="$u" :size="20" class="ring-2 ring-surface"/>@endforeach</span>
            @endif
        </span>
    @endif
@if ($href)
    </a>
@else
    </button>
@endif
