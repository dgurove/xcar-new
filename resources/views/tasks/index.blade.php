{{-- Задачи (13.12.2026, `Http\Tasks\TaskController`): главная CRM по логотипу и первая вкладка XCAR Tasks. Пилюли «Мои»,
     «Менеджеры», «Поручил», «Все»; группы по сроку («Без срока» свёрнута), во «Всех» — по людям. Строка открывает окно машины
     (CRM) или шторку её страницы (XCAR Tasks); в окне сверху — плашка задачи (`admin.car.task-plate`): кто, срок, «Передать…».
     «+ Поручить» — справа в тулбаре. --}}
@php
    $pills = \App\Http\Tasks\TaskController::VIEWS;
    $groupsMeta = \App\Http\Tasks\TaskController::GROUPS;
    $manual = collect($groups ?? [])->flatten()->merge(collect($people ?? [])->flatMap(fn ($p) => $p['tasks']))
        ->filter(fn ($t) => $t->isManual() && ! $t->offer_id)->unique('id');
    $whoRows = $view !== 'mine';
@endphp
<x-ui.shell title="Задачи" :detail="$detail" :back="false">
    {{-- «+ Поручить» — в строке заголовка (пилюлям — свой ряд); в XCAR Tasks рядом аватар с меню. --}}
    <x-slot:actions class="!w-auto ml-auto">
        <div class="contents" data-controller="sheet">
            <button type="button" class="btn btn-s btn-accent rounded-full" data-action="sheet#open" aria-label="Поручить"><x-ui.icon name="plus" class="size-4"/><span class="hidden sm:inline"> Поручить</span></button>
            @include('tasks.new-sheet', ['id' => 'task-new', 'offer' => null])
        </div>
        @unless ($crm)<x-ui.me-menu/>@endunless
    </x-slot:actions>
    <x-ui.toolbar :pills="$pills" :pill="$view" pill-param="view" :pill-home="\App\Http\Tasks\TaskController::home(auth()->user())" :pill-drop="['who', 'peek', 'open']" :counts="$counts" name="tasks"/>

    <div id="list" class="mt-4 flex flex-col gap-6" data-tasks>
        @if ($who)
            <a href="/?view=all" class="task-who" data-turbo-action="replace"><x-ui.icon name="chevron-left" class="size-4"/><x-ui.avatar :user="$who" :size="24"/><span>{{ $who->name }}</span></a>
        @endif
        @if ($empty)
            <x-ui.empty>Задач нет</x-ui.empty>
        @elseif ($people)
            @foreach ($people as $p)
                <section>
                    <a href="/?view=all&who={{ $p['user']->id }}" class="list-head task-person" data-turbo-action="replace">
                        <x-ui.avatar :user="$p['user']" :size="24"/>{{ $p['user']->name }}
                        <span class="nums">{{ $p['tasks']->where('quiet', false)->count() }}</span>
                        @if ($p['late'])<span class="nums !text-danger">{{ $p['late'] }} просрочено</span>@endif
                    </a>
                    <div class="list">
                        @foreach ($p['tasks']->where('quiet', false)->take(8) as $task)<x-task.row :task="$task" :crm="$crm" :who="$task->users->count() > 1"/>@endforeach
                        @if ($p['tasks']->where('quiet', false)->count() > 8)
                            <a href="/?view=all&who={{ $p['user']->id }}" class="row text-accent-text" data-turbo-action="replace">Ещё {{ $p['tasks']->where('quiet', false)->count() - 8 }}</a>
                        @endif
                    </div>
                </section>
            @endforeach
        @else
            @foreach ($groups as $key => $tasks)
                @if ($key === 'quiet' || $key === 'done')
                    <details class="task-fold" @if ($key === 'done' && $view === 'given') open @endif>
                        <summary class="list-head">{{ $groupsMeta[$key] }} <span class="nums">{{ $tasks->count() }}</span><x-ui.icon name="chevron-down" class="task-fold-chev size-4"/></summary>
                        <div class="list">@foreach ($tasks as $task)<x-task.row :task="$task" :crm="$crm" :who="$whoRows"/>@endforeach</div>
                    </details>
                @else
                    <section>
                        <h2 @class(['list-head', '!text-danger' => $key === 'late'])>{{ $groupsMeta[$key] }} <span class="nums">{{ $tasks->count() }}</span></h2>
                        <div class="list">@foreach ($tasks as $task)<x-task.row :task="$task" :crm="$crm" :who="$whoRows" :person="$view === 'managers'"/>@endforeach</div>
                    </section>
                @endif
            @endforeach
        @endif
    </div>

    {{-- Поручения без машины — своей шторкой: что, кто поручил, срок, «Готово», «Отменить». --}}
    @foreach ($manual as $task)
        @include('tasks.manual-sheet', ['task' => $task])
    @endforeach
    @if ($crm)<x-mail.window/>@endif
</x-ui.shell>
