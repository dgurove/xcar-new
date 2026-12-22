{{-- «Отложить» (22.12.2026, `Tasks\Actions\SnoozeTask`): на сколько — сегментом, «Дата» открывает календарь; почему — обязательно, его
     видят в «Отложено», в «Истории» и админ у сотрудника. Открывают пункт «⋯» шага (`x-task.menu`). --}}
@php $id = 'task-snooze-'.$task->id; @endphp
<div class="contents" data-controller="sheet" data-action="{{ $id }}:open@window->sheet#open">
    <x-ui.sheet :id="$id" title="Отложить задачу">
        <form method="post" action="/tasks/{{ $task->id }}/snooze" class="flex flex-col gap-4" data-ready data-controller="reveal">
            @csrf
            <p class="text-ink-muted">{{ $task->title }}</p>
            <x-ui.segment name="when" :options="['d1' => 'Завтра', 'd3' => '3 дня', 'd7' => 'Неделя', 'date' => 'Дата']" value="d1" pick/>
            <div class="fields" data-reveal-target="pane" data-reveal-key="date" hidden>
                <x-ui.field name="until" :id="$id.'-until'" label="До" type="date" :min="now()->addDay()->format('Y-m-d')" :sheet="$id"/>
            </div>
            <div class="fields"><x-ui.field name="why" :id="$id.'-why'" label="Почему" type="textarea" rows="2" required :sheet="$id"/></div>
            <x-ui.sheet-foot>Отложить</x-ui.sheet-foot>
        </form>
    </x-ui.sheet>
</div>
