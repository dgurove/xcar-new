{{-- XCAR Tasks менеджера (13.12.2026): его дела по сделкам (`Deal::managerTask`) — что сделать, машина, срок (просрочено — красным).
     Строка — его сделка на сайте шторкой (`x-ui.deal-sheet`). Поставщика менеджеру не показываем: ни логотипа, ни номера убытка. --}}
@php $groupsMeta = \App\Http\Tasks\TaskController::GROUPS; @endphp
<x-ui.shell title="Задачи" :back="false">
    <x-slot:actions class="!w-auto ml-auto"><x-ui.me-menu/></x-slot:actions>
    <div id="list" class="flex flex-col gap-6" data-tasks>
        @if ($empty)
            <x-ui.empty>Задач нет</x-ui.empty>
        @else
            @foreach ($groups as $key => $tasks)
                <section>
                    <h2 @class(['list-head', '!text-danger' => $key === 'late'])>{{ $groupsMeta[$key] }} <span class="nums">{{ $tasks->count() }}</span></h2>
                    <div class="list">
                        @foreach ($tasks as $task)
                            @php
                                $href = $task->action['href'] ?? $task->deal?->href();
                                $late = $task->late();
                                $year = $task->offer?->carRecord()->year;
                            @endphp
                            <a href="{{ $href ? (str_starts_with($href, 'http') ? $href : \App\Support\Surface::Site->url($href)) : '#' }}" class="row task-row" data-deal-sheet data-turbo="false">
                                <span class="min-w-0 flex-1">
                                    <span class="task-title">{{ $task->title }}</span>
                                    @if ($task->offer)<span class="row-sub task-car"><span class="row-title">{{ $task->offer->title() }}@if ($year) <span class="cell-year">{{ $year }}</span>@endif</span></span>@endif
                                </span>
                                @if ($task->due_at)
                                    <span class="task-end"><span @class(['nums', 'text-danger' => $late, 'text-ink-muted' => ! $late])>{{ \App\Http\Tasks\TaskController::due($task->due_at) }}</span></span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach
        @endif
    </div>
</x-ui.shell>
