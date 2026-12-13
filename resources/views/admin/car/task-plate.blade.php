{{-- Шторки задач машины — на странице и в окне машины (14.12.2026: блока задач над ходом сделки больше нет, владелец выбрал макет —
     кто и сколько висит справа у шага «Хода сделки» и «Вывоза», `x-task.owner`). Пункты «⋯» хода (`x-route.path`) открывают их:
     «Передать задачу…» (`tasks.pass-sheet`), «Отменить поручение» (переспрос и отправка), «Поручить…» (`tasks.new-sheet`). --}}
@php
    $me = auth()->user();
    $newSheet ??= true;
    $tasks = $me?->canEditDeals()
        ? \App\Tasks\Task::open()->where('offer_id', $offer->id)->where('kind', '!=', \App\Tasks\Kind::Manager->value)->with('users:id')->get()
        : collect();
    $staffList = $me?->canEditDeals() ? \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get() : collect();
@endphp
@foreach ($tasks as $task)
    @if ($task->passableBy($me))@include('tasks.pass-sheet', ['task' => $task, 'staff' => $staffList])@endif
    @if ($task->cancellableBy($me))
        <form method="post" action="/tasks/{{ $task->id }}/cancel" class="hidden" data-controller="autosubmit" data-action="task-cancel-{{ $task->id }}:open@window->autosubmit#submit" data-turbo-confirm="Отменить поручение?" data-turbo-confirm-label="Отменить поручение" data-turbo-confirm-danger>@csrf</form>
    @endif
@endforeach
@if ($newSheet && $me?->canEditDeals())
    <div class="contents" data-controller="sheet" data-action="task-new-{{ $offer->number }}:open@window->sheet#open">
        @include('tasks.new-sheet', ['id' => 'task-new-'.$offer->number, 'offer' => $offer, 'staff' => $staffList])
    </div>
@endif
