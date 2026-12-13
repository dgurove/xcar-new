{{-- Задача по машине — верхом окна и страницы машины (вариант А макетов, 14.12.2026): одна строка — значок дела, что сделать, кто, срок
     (свежая просрочка тёмным, залежавшаяся — красным); ниже — кнопка дела (та же, что у строки вкладки, `x-deal.todo-button`), у поручения —
     «Готово». Кто делает — только у чужого (дело менеджера, задача другого, «передал …»): у своей это шум. «Пропустить» нет — это ↓ окна.
     «Передать задачу…», «Отменить поручение» и «Поручить…» — в «✏️ Сделка» (`CarView::actions`), шторки — здесь. --}}
@php
    $me = auth()->user();
    $sheetOnly ??= false;
    $newSheet ??= true;
    $plate = ! $sheetOnly && $me?->canEditDeals()
        ? \App\Tasks\Task::open()->where('offer_id', $offer->id)->where('kind', '!=', \App\Tasks\Kind::Manager->value)->with(['users' => fn ($u) => $u->with(\App\Users\User::withAvatar()), 'author'])
            ->orderByRaw("tasks.kind = 'manager'")->orderByRaw('tasks.quiet')->orderByRaw('tasks.due_at is null, tasks.due_at')->get()
        : collect();
    $staffList = $me?->canEditDeals() ? \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get() : collect();
@endphp
@if ($plate->isNotEmpty())
    <div class="task-plates w-full">
        @foreach ($plate as $task)
            @php
                $manager = $task->kind === \App\Tasks\Kind::Manager;
                [$when, $tone] = \App\Http\Tasks\TaskController::when($task);
                $button = ! $manager && is_array($task->action) && empty($task->action['row']) && empty($task->action['batch']) ? $task->action : null;
                $mineTask = $me && $task->users->contains('id', $me->id);
                $who = $manager || ! $mineTask || $task->passed_at;
            @endphp
            <div class="task-plate">
                <div class="task-plate-row">
                    <x-ui.row-icon><x-ui.icon :name="$task->kind->icon()" class="size-5"/>@if ($task->urgent)<span class="task-dot"></span>@endif</x-ui.row-icon>
                    <span class="min-w-0 flex-1">
                        <span class="block">{{ $task->title }}</span>
                        @if ($who)<span class="block text-sm text-ink-muted">{{ $manager ? 'менеджер ' : '' }}{{ $task->users->map->shortName()->implode(', ') }}@if ($task->passed_at && $task->passer), передал {{ $task->passer->shortName() }}@endif</span>@endif
                        @if ($task->note)<span class="block whitespace-pre-line text-sm text-ink-muted">{{ $task->note }}</span>@endif
                    </span>
                    @if ($when !== '')<span class="nums shrink-0 text-sm {{ $tone ?: 'text-ink-muted' }}">{{ $when }}</span>@endif
                </div>
                @if ($button || $task->finishableBy($me))
                    <div class="task-plate-acts">
                        @if ($button)<x-deal.todo-button :button="$button" group/>@endif
                        @if ($task->finishableBy($me))
                            <form method="post" action="/tasks/{{ $task->id }}/done" class="contents">@csrf<button type="submit" class="btn btn-s btn-accent">Готово</button></form>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    @foreach ($plate as $task)
        @if ($task->passableBy($me))@include('tasks.pass-sheet', ['task' => $task, 'staff' => $staffList])@endif
        @if ($task->cancellableBy($me))
            <form method="post" action="/tasks/{{ $task->id }}/cancel" class="hidden" data-controller="autosubmit" data-action="task-cancel-{{ $task->id }}:open@window->autosubmit#submit" data-turbo-confirm="Отменить поручение?" data-turbo-confirm-label="Отменить поручение" data-turbo-confirm-danger>@csrf</form>
        @endif
    @endforeach
@endif
@if ($newSheet && $me?->canEditDeals())
    <div class="contents" data-controller="sheet" data-action="task-new-{{ $offer->number }}:open@window->sheet#open">
        @include('tasks.new-sheet', ['id' => 'task-new-'.$offer->number, 'offer' => $offer, 'staff' => $staffList])
    </div>
@endif
