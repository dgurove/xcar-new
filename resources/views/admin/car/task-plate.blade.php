{{-- Шторки задач машины — на странице и в окне машины (14.12.2026: блока задач над ходом сделки больше нет, владелец выбрал макет —
     кто и сколько висит справа у шага «Хода сделки» и «Вывоза», `x-task.owner`). Пункты «⋯» хода (`x-route.path`) открывают их:
     «Передать задачу…» (`tasks.pass-sheet`), «Отложить» (`tasks.snooze-sheet`), «Отменить задачу» (переспрос и отправка), «Задача сотруднику» (`tasks.new-sheet`). --}}
@php
    $me = auth()->user();
    $newSheet ??= true;
    $tasks = $me?->canEditDeals()
        ? \App\Tasks\Task::openOnCar($offer->id)
        : collect();
    // Сотрудники — только когда их список рисуется: «Задача сотруднику» приходит фоном (`DeferredSheets`), а без задач передавать нечего.
    $staffList = null;
    $staff = function () use (&$staffList, $me) {
        return $staffList ??= $me?->canEditDeals() ? \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get() : collect();
    };
@endphp
@foreach ($tasks as $task)
    @if ($task->passableBy($me))@include('tasks.pass-sheet', ['task' => $task, 'staff' => $staff()])@endif
    @if ($task->snoozableBy($me) && ! $task->snoozed())@include('tasks.snooze-sheet', ['task' => $task])@endif
    @if ($task->cancellableBy($me))
        <form method="post" action="/tasks/{{ $task->id }}/cancel" class="hidden" data-controller="autosubmit" data-action="task-cancel-{{ $task->id }}:open@window->autosubmit#submit" data-turbo-confirm="Отменить задачу?" data-turbo-confirm-label="Отменить задачу" data-turbo-confirm-danger>@csrf</form>
    @endif
@endforeach
@if ($newSheet && $me?->canEditDeals())
    <div class="contents" data-controller="sheet" data-action="task-new-{{ $offer->number }}:open@window->sheet#open">
        @if ($held = \App\Offers\DeferredSheets::hold('task-new-'.$offer->number, 'task.new', []))
        {{ $held }}
        @else
        @include('tasks.new-sheet', ['id' => 'task-new-'.$offer->number, 'offer' => $offer, 'staff' => $staff()])
        @endif
    </div>
@endif
