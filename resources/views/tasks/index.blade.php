{{-- Задачи (вариант А макетов, 14.12.2026, владелец: «А, стопки и очередь; „Сейчас“ не нужно, „Команду“ не просил, „+“ бесполезный»):
     свои задачи стопками по делу — «По делу», «До сделки» (пачки — ссылкой на вкладку), «Без срока». Телефон — стопки от края до края,
     нажатие раскрывает машины (одна стопка, `?open=` — состояние в адресе, `task_stacks_controller`), машина — окном, ↑ ↓ окна идут
     по машинам открытой стопки (кнопки «Начать по очереди» нет, владелец 14.12: «нахуя она»); сделал — строка уходит, окно само на следующей. ПК — стопки слева, машины открытой посередине
     с той же высоты, окно справа. «Менеджеры» — так же, стопка на менеджера (владелец 14.12: «как в „Мои“ по делам, так и тут по
     менеджерам, а не всё в раскрытом виде»): аватар и имя, под ними фото машин и самая давняя просрочка, внутри — машины и что сделать.
     «Сотрудники» — так же по сотрудникам, только админам; своих задач нет — открывается на них (`TaskController::views`). --}}
@php
    // «Мои» — разделами, «Менеджеры» — одним списком людей без заголовка.
    $sections = $view !== 'mine' ? ['people' => null] : ['work' => 'По делу', 'batch' => 'До сделки', 'quiet' => 'Без срока'];
@endphp
<x-ui.shell title="Задачи" :detail="$detail" :back="false">
    @unless ($crm)
        <x-slot:actions class="!w-auto ml-auto"><x-ui.me-menu/></x-slot:actions>
    @endunless
    <x-ui.toolbar :pills="$views" :pill="$view" pill-param="view" :pill-home="array_key_first($views)" :pill-drop="['peek', 'open']" :counts="$counts" name="tasks"/>

    <div id="list" class="mt-4" data-tasks>
        @if ($empty)
            <x-ui.empty>Задач нет</x-ui.empty>
        @else
            <div class="task-board" data-controller="task-stacks" data-task-stacks-open-value="{{ $open }}">
                {{-- ПК: стопки колонкой слева, машины открытой — посередине. --}}
                <nav class="task-nav">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        @if ($title && $key !== 'work')<div class="task-nav-head">{{ $title }}</div>@endif
                        @foreach ($stacks[$key] as $st)<x-task.stack-head :stack="$st" :covers="$covers" nav :crm="$crm" :open="$st['key'] === $open" data-task-stacks-target="nav"/>@endforeach
                    @endforeach
                </nav>
                <div class="task-main">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        <section @class(['task-section', 'is-open' => collect($stacks[$key])->contains(fn ($st) => $st['key'] === $open)])>
                            @if ($title)<h2 class="list-head">{{ $title }}@if ($key === 'work') <span class="nums">{{ collect($stacks[$key])->sum('count') }}</span>@endif</h2>@endif
                            <div class="list">
                                @foreach ($stacks[$key] as $st)
                                    @php $isOpen = $st['key'] === $open; $person = $st['user'] !== null; @endphp
                                    <div @class(['task-stack', 'is-open' => $isOpen]) data-task-stacks-target="stack" data-key="{{ $st['key'] }}">
                                        <x-task.stack-head :stack="$st" :covers="$covers" :open="$isOpen" :crm="$crm"/>
                                        @unless (! $person && $st['kind']->batch())
                                            <div class="task-stack-body" @unless ($isOpen) hidden @endunless>
                                                <div class="task-rows">@foreach ($st['tasks'] as $task)<x-task.car-row :task="$task" :cover="$covers[$task->offer_id] ?? null" :crm="$crm" :hidden="! $isOpen" :queue="$st['key']" :sub="$person ? $task->title : null"/>@endforeach</div>
                                            </div>
                                        @endunless
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
    @if ($crm)<x-mail.window/>@endif
</x-ui.shell>
