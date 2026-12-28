{{-- Задачи машины в «⋯» шага «Хода сделки» — группой пунктов (вынесено из `x-route.path` 22.12.2026: тот же «⋯» у письма поставщика,
     переоценки и доп. просьбы): передать, отложить или вернуть, поставленная сделана или отменить, «Задача сотруднику» (28.12.2026). Шторки — `admin.car.task-plate`.
     `tasks` — открытые задачи машины, `offer` — она сама. --}}
@props(['tasks', 'offer'])
@php
    $me = auth()->user();
    $tasks = collect($tasks);
    $steps = $tasks->reject(fn ($t) => $t->kind->lane());
    // Задач две (шаг и «Новая цена сделки», 29.12.2026) — пункты называют свою, иначе «Отложить задачу» стояло дважды.
    $named = fn ($t, string $verb, string $one) => $steps->count() > 1 ? $verb.': '.(\App\Http\Tasks\TaskController::short($t) ?: $t->title) : $one;
@endphp
@if ($me?->canEditDeals())
    <div class="menu-group">
        @foreach ($tasks as $task)
            @if ($task->passableBy($me))
                <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="task-pass-{{ $task->id }}:open"><x-ui.icon name="people" class="size-5"/><span class="min-w-0 flex-1 truncate text-left">{{ $task->kind->lane() ? 'Передать вывоз' : $named($task, 'Передать', 'Передать задачу') }}</span></button>
            @endif
            @if ($task->snoozed() && $task->snoozableBy($me))
                <form method="post" action="/tasks/{{ $task->id }}/snooze" class="contents">@csrf<input type="hidden" name="when" value="now"><button class="menu-item w-full" role="menuitem"><x-ui.icon name="undo" class="size-5"/><span class="min-w-0 flex-1 truncate text-left">{{ $task->kind->lane() ? 'Вернуть вывоз из отложенных' : $named($task, 'Вернуть', 'Вернуть из отложенных') }}</span></button></form>
            @elseif ($task->snoozableBy($me))
                <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="task-snooze-{{ $task->id }}:open"><x-ui.icon name="wait" class="size-5"/><span class="min-w-0 flex-1 truncate text-left">{{ $task->kind->lane() ? 'Отложить вывоз' : $named($task, 'Отложить', 'Отложить задачу') }}</span></button>
            @endif
            @if ($task->finishableBy($me))
                <form method="post" action="/tasks/{{ $task->id }}/done" class="contents">@csrf<button class="menu-item w-full" role="menuitem"><x-ui.icon name="done" class="size-5"/><span class="min-w-0 flex-1 truncate text-left">Сделано: {{ $task->title }}</span></button></form>
            @endif
            @if ($task->cancellableBy($me))
                <button type="button" class="menu-item w-full text-danger" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="task-cancel-{{ $task->id }}:open"><x-ui.icon name="cancel" class="size-5"/><span class="min-w-0 flex-1 truncate text-left">{{ $named($task, 'Отменить', 'Отменить задачу') }}</span></button>
            @endif
        @endforeach
        <button type="button" class="menu-item is-next w-full" role="menuitem" data-controller="emit" data-action="emit#send" data-emit-event-param="task-new-{{ $offer->number }}:open"><x-ui.icon name="person" class="size-5"/>Задача сотруднику</button>
    </div>
@endif
