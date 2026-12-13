{{-- Задача по машине — верхом окна и страницы машины (вариант А макетов, 14.12.2026): одна строка — значок дела, что сделать, кто, срок
     (свежая просрочка тёмным, залежавшаяся — красным); ниже — кнопка дела (та же, что у строки вкладки, `x-deal.todo-button`), у поручения —
     «Готово». Из стопки задач (`?open=` вида) — ещё «Пропустить»: следующая машина стопки в том же окне. «Передать задачу…», «Отменить
     поручение» и «Поручить…» — в «✏️ Сделка» (`CarView::actions`), шторки — здесь. Дело менеджера — кто и до когда, без кнопок. --}}
@php
    $me = auth()->user();
    $sheetOnly ??= false;
    $newSheet ??= true;
    $plate = ! $sheetOnly && $me?->canEditDeals()
        ? \App\Tasks\Task::open()->where('offer_id', $offer->id)->with(['users' => fn ($u) => $u->with(\App\Users\User::withAvatar()), 'author'])
            ->orderByRaw("tasks.kind = 'manager'")->orderByRaw('tasks.quiet')->orderByRaw('tasks.due_at is null, tasks.due_at')->get()
        : collect();
    $staffList = $me?->canEditDeals() ? \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get() : collect();
    // Очередь стопки: следующая машина того же дела у меня.
    $queue = (string) request('open');
    $next = null;
    if ($queue !== '' && ($kind = \App\Tasks\Kind::tryFrom($queue)) && $me) {
        $list = \App\Http\Tasks\TaskController::ordered(\App\Tasks\Task::open()->of($me)->where('kind', $kind->value)->whereNotNull('offer_id')->with('offer:id,number')->get());
        $at = $list->search(fn ($t) => $t->offer_id === $offer->id);
        $next = $at !== false ? $list->get($at + 1)?->offer : null;
    }
@endphp
@if ($plate->isNotEmpty())
    <div class="task-plates w-full">
        @foreach ($plate as $task)
            @php
                $manager = $task->kind === \App\Tasks\Kind::Manager;
                [$when, $tone] = \App\Http\Tasks\TaskController::when($task);
                $button = ! $manager && is_array($task->action) && empty($task->action['row']) && empty($task->action['batch']) ? $task->action : null;
                $mine = $queue !== '' && $task->kind->value === $queue;
            @endphp
            <div class="task-plate">
                <div class="task-plate-row">
                    <x-ui.row-icon><x-ui.icon :name="$task->kind->icon()" class="size-5"/>@if ($task->urgent)<span class="task-dot"></span>@endif</x-ui.row-icon>
                    <span class="min-w-0 flex-1">
                        <span class="block">{{ $task->title }}</span>
                        <span class="block text-sm text-ink-muted">{{ $manager ? 'менеджер ' : '' }}{{ $task->users->map->shortName()->implode(', ') }}@if ($task->passed_at && $task->passer), передал {{ $task->passer->shortName() }}@endif</span>
                        @if ($task->note)<span class="block whitespace-pre-line text-sm text-ink-muted">{{ $task->note }}</span>@endif
                    </span>
                    @if ($when !== '')<span class="nums shrink-0 text-sm {{ $tone ?: 'text-ink-muted' }}">{{ $when }}</span>@endif
                </div>
                @if ($button || $task->finishableBy($me) || ($mine && $next))
                    <div class="task-plate-acts">
                        @if ($button)<x-deal.todo-button :button="$button" group/>@endif
                        @if ($task->finishableBy($me))
                            <form method="post" action="/tasks/{{ $task->id }}/done" class="contents">@csrf<button type="submit" class="btn btn-s btn-accent">Готово</button></form>
                        @endif
                        @if ($mine && $next)
                            <a href="{{ \App\Support\Detail::url($next->number, ['open' => $queue]) }}" class="btn btn-s btn-quiet" data-turbo-frame="detail" data-turbo-prefetch="false">Пропустить</a>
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
