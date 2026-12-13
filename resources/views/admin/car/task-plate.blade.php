{{-- Задачи по машине (13.12.2026) — верхом окна машины и страницы: что сделать, кто, срок; главная кнопка дела (та же, что у строки
     вкладки, `x-deal.todo-button`), «Передать…», у поручения — «Готово» и «Отменить»; дело менеджера — кто и до когда. Задачи нет —
     плашки нет; «Поручить…» — пунктом «⋯» машины (`CarView::actions`), шторка — здесь. Только сотрудникам сделок. --}}
@php
    $me = auth()->user();
    // Страница машины: плашка — среди плашек дел (`sheetOnly` нет), шторка «Поручить» — отдельно (`sheetOnly`), чтобы пустая плашка
    // не давала блоку плашек отступ.
    $sheetOnly ??= false;
    $newSheet ??= true;
    $plate = ! $sheetOnly && $me?->canEditDeals()
        ? \App\Tasks\Task::open()->where('offer_id', $offer->id)->with(['users' => fn ($u) => $u->with(\App\Users\User::withAvatar()), 'author'])
            ->orderByRaw("tasks.kind = 'manager'")->orderByRaw('tasks.quiet')->orderByRaw('tasks.due_at is null, tasks.due_at')->get()
        : collect();
    $staffList = $me?->canEditDeals() ? \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get() : collect();
@endphp
@if ($plate->isNotEmpty())
    <div class="list task-plate w-full">
        @foreach ($plate as $task)
            @php
                $manager = $task->kind === \App\Tasks\Kind::Manager;
                $late = ! $task->quiet && $task->late();
                $button = ! $manager && is_array($task->action) && empty($task->action['row']) && empty($task->action['batch']) ? $task->action : null;
                $passable = $task->passableBy($me);
            @endphp
            <div class="row flex-col items-stretch gap-2">
                <div class="flex items-start gap-3">
                    <span class="task-plate-people">@foreach ($task->users->take(2) as $u)<x-ui.avatar :user="$u" :size="28" class="ring-2 ring-surface"/>@endforeach</span>
                    <span class="min-w-0 flex-1">
                        <span class="block">{{ $task->title }}</span>
                        <span class="block text-sm text-ink-muted">{{ $manager ? 'менеджер ' : '' }}{{ $task->users->map->shortName()->implode(", ") }}@if ($task->passed_at && $task->passer), передал {{ $task->passer->name }}@endif</span>
                        @if ($task->note)<span class="block whitespace-pre-line text-sm text-ink-muted">{{ $task->note }}</span>@endif
                    </span>
                    @if ($task->due_at && ! $task->quiet)
                        <span @class(['nums shrink-0 text-sm', 'text-danger' => $late, 'text-ink-muted' => ! $late])>{{ \App\Http\Tasks\TaskController::due($task->due_at) }}</span>
                    @endif
                </div>
                @if ($button || $passable || $task->finishableBy($me) || $task->cancellableBy($me))
                    <div class="task-plate-acts">
                        @if ($button)<x-deal.todo-button :button="$button" group/>@endif
                        @if ($task->finishableBy($me))
                            <form method="post" action="/tasks/{{ $task->id }}/done" class="contents">@csrf<button type="submit" class="btn btn-s btn-accent">Готово</button></form>
                        @endif
                        @if ($passable)
                            <button type="button" class="btn btn-s btn-quiet" data-controller="emit" data-action="emit#send" data-emit-event-param="task-pass-{{ $task->id }}:open">Передать…</button>
                        @endif
                        @if ($task->cancellableBy($me))
                            <form method="post" action="/tasks/{{ $task->id }}/cancel" class="contents" data-turbo-confirm="Отменить поручение?" data-turbo-confirm-label="Отменить поручение" data-turbo-confirm-danger>@csrf<button type="submit" class="btn btn-s btn-quiet">Отменить</button></form>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    @foreach ($plate as $task)
        @if ($task->passableBy($me))@include('tasks.pass-sheet', ['task' => $task, 'staff' => $staffList])@endif
    @endforeach
@endif
@if ($newSheet && $me?->canEditDeals())
    <div class="contents" data-controller="sheet" data-action="task-new-{{ $offer->number }}:open@window->sheet#open">
        @include('tasks.new-sheet', ['id' => 'task-new-'.$offer->number, 'offer' => $offer, 'staff' => $staffList])
    </div>
@endif
