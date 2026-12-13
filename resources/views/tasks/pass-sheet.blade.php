{{-- «Передать…» (13.12.2026, `PassTask`): кому (одному или нескольким), комментарий; «И следующие по этой машине» — машина за ними до
     конца сделки. Задача остаётся у них до выполнения, следующие по машине — по раскладке (или за ними, если отмечено). --}}
@php $staff ??= \App\Users\User::whereIn('id', \App\Tasks\Owners::staffIds())->with(\App\Users\User::withAvatar())->orderBy('name')->get(); @endphp
<div class="contents" data-controller="sheet" data-action="task-pass-{{ $task->id }}:open@window->sheet#open">
    <x-ui.sheet :id="'task-pass-'.$task->id" title="Передать задачу">
        <form method="post" action="/tasks/{{ $task->id }}/pass" class="flex flex-col gap-4">
            @csrf
            <p class="text-ink-muted">{{ $task->title }}</p>
            <x-task.people :staff="$staff" :value="old('users', [])"/>
            <div class="fields">
                <x-ui.field name="note" label="Комментарий" type="textarea" :sheet="'task-pass-'.$task->id"/>
            </div>
            @if ($task->deal_id)
                <label class="check"><input type="checkbox" name="pin" value="1"><span>И следующие по этой машине</span></label>
            @endif
            <x-ui.sheet-foot>Передать</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
