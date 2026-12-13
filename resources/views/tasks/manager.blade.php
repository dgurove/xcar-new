{{-- XCAR Tasks менеджера (13–14.12.2026): его дела по сделкам (`Deal::managerTask`) группами по сроку — фото машины, что сделать, машина,
     срок. Строка — его сделка на сайте шторкой (`x-ui.deal-sheet`). Поставщика менеджеру не показываем: ни логотипа, ни номера убытка. --}}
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
                    <div class="list task-flat">
                        @foreach ($tasks as $task)
                            @php
                                $href = $task->action['href'] ?? $task->deal?->href();
                                [$when, $tone] = \App\Http\Tasks\TaskController::when($task);
                                $year = $task->offer?->carRecord()->year;
                            @endphp
                            <a href="{{ $href ? (str_starts_with($href, 'http') ? $href : \App\Support\Surface::Site->url($href)) : '#' }}" class="row task-car" data-deal-sheet data-turbo="false">
                                @if ($cover = $covers[$task->offer_id] ?? null)<img src="{{ $cover }}" alt="" class="task-thumb" decoding="async">@else<span class="task-thumb"></span>@endif
                                <span class="min-w-0 flex-1">
                                    <span class="block">{{ $task->title }}</span>
                                    @if ($task->offer)<span class="task-car-sub">{{ $task->offer->title() }}@if ($year) {{ $year }}@endif</span>@endif
                                </span>
                                @if ($when !== '')<span class="task-when nums {{ $tone }}">{{ $when }}</span>@endif
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach
        @endif
    </div>
</x-ui.shell>
