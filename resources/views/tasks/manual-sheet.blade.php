{{-- Поручение без машины (13.12.2026): что, подробности, кто поручил и кому, срок; «Готово» — исполнитель, «Отменить» — автор или админ. --}}
@php $me = auth()->user(); @endphp
<div class="contents" data-controller="sheet" data-action="task-{{ $task->id }}:open@window->sheet#open">
    <x-ui.sheet :id="'task-'.$task->id" title="Поручение" :open="(string) request('open') === (string) $task->id">
        <div class="flex flex-col gap-4">
            <div>
                <p class="text-lg">{{ $task->title }}</p>
                @if ($task->note)<p class="mt-2 whitespace-pre-line text-ink-muted">{{ $task->note }}</p>@endif
            </div>
            <div class="list">
                @if ($task->author)<div class="row"><x-ui.avatar :user="$task->author" :size="28"/><span class="min-w-0 flex-1">{{ $task->author->name }}</span><span class="text-sm text-ink-muted">поручил</span></div>@endif
                @foreach ($task->users as $u)<div class="row"><x-ui.avatar :user="$u" :size="28"/><span class="min-w-0 flex-1">{{ $u->name }}</span><span class="text-sm text-ink-muted">делает</span></div>@endforeach
                @if ($task->due_at && ! $task->done_at)<div class="row"><span class="min-w-0 flex-1 text-ink-muted">Срок</span><span @class(['nums', 'text-danger' => $task->late()])>{{ $task->due_at->setTimezone('Europe/Moscow')->format('d.m H:i') }}</span></div>@endif
            </div>
            @if ($task->finishableBy($me) || $task->cancellableBy($me))
                <div class="flex gap-2">
                    @if ($task->finishableBy($me))
                        <form method="post" action="/tasks/{{ $task->id }}/done" class="contents">@csrf<button type="submit" class="btn btn-accent min-w-0 flex-1" data-action="sheet#close">Готово</button></form>
                    @endif
                    @if ($task->cancellableBy($me))
                        <form method="post" action="/tasks/{{ $task->id }}/cancel" class="contents" data-turbo-confirm="Отменить поручение?" data-turbo-confirm-label="Отменить поручение" data-turbo-confirm-danger>@csrf<button type="submit" class="btn btn-quiet">Отменить</button></form>
                    @endif
                </div>
            @endif
        </div>
    </x-ui.sheet>
</div>
