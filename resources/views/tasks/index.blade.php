{{-- Задачи (вариант А макетов, 14.12.2026, владелец: «А, стопки и очередь; „Сейчас“ не нужно, „Команду“ не просил, „+“ бесполезный»):
     свои задачи стопками по делу — без заголовка, ниже «Без срока»; пачка (одно дело над многими машинами) — такая же стопка, её машины
     раскрываются здесь же (16.12.2026; до того — разделом «Во вкладках» ссылкой на вкладку, владелец: «неудобно и непонятно»). Телефон — стопки от края до края,
     нажатие раскрывает машины (одна стопка, `?open=` — состояние в адресе, `task_stacks_controller`), машина — окном, ↑ ↓ окна идут
     по машинам открытой стопки (кнопки «Начать по очереди» нет, владелец 14.12: «нахуя она»); сделал — строка уходит, окно само на следующей. ПК — стопки слева, машины открытой посередине
     с той же высоты, окно справа. «Менеджеры» — так же, стопка на менеджера (владелец 14.12: «как в „Мои“ по делам, так и тут по
     менеджерам, а не всё в раскрытом виде»): аватар и имя, под ними фото машин и самая давняя просрочка, внутри — машины и что сделать.
     «Сотрудники» — так же по сотрудникам, только админам; своих задач нет — открывается на них (`TaskController::views`). --}}
@php
    // «Мои» — разделами, «Менеджеры» — одним списком людей без заголовка.
    $sections = $view !== 'mine' && ! $who ? ['people' => null] : ['work' => null, 'quiet' => 'Без срока', 'snoozed' => null];
    // «Сотрудники» без выбранного — просто список людей ссылками: нажатие — его задачи по делу (`?who=`), сверху «‹ Сотрудники».
    $peopleList = $view === 'staff' && ! $who;
@endphp
{{-- Заголовок и пилюли — свой блок первым в доске, не ряд оболочки (14.12.2026, владелец: «колонки на разной высоте»): на ПК он
     в левой колонке над стопками, машины и окно справа начинаются с одной линии, как в почте; на телефоне — сверху, как было. --}}
<x-ui.shell title="Задачи" :heading="false" :detail="$detail" :back="false">
    <div id="list" data-tasks>
        <div @class(['task-board', 'task-board--flat' => $peopleList]) data-controller="task-stacks" data-task-stacks-open-value="{{ $open }}">
            <div class="task-top">
                <div class="flex items-center gap-4"><h1 class="head-title text-xl sm:text-2xl">Задачи</h1>@unless ($crm)<div class="ml-auto"><x-ui.me-menu/></div>@endunless</div>
                <x-ui.toolbar :pills="$views" :pill="$view" pill-param="view" :pill-home="array_key_first($views)" :pill-drop="['peek', 'open', 'who']" :counts="$counts" name="tasks"/>
                @if ($who)
                    <div class="task-who">
                        <a href="/?view=staff" class="task-back"><x-ui.icon name="back" class="size-5"/>Сотрудники</a>
                        <div class="task-who-name"><span class="min-w-0 truncate">{{ $who->name }}</span><x-ui.avatar :user="$who" :size="20"/></div>
                    </div>
                @endif
            </div>
        @if ($peopleList && ! $empty)
            <div class="list">
                @foreach ($stacks['people'] ?? [] as $st)<x-task.stack-head :stack="$st" :covers="$covers" :crm="$crm" :link="'/?view=staff&who='.$st['user']->id"/>@endforeach
            </div>
        @elseif ($empty)
            <div class="task-main"><x-ui.empty>Задач нет</x-ui.empty></div>
        @else
                {{-- ПК: стопки колонкой слева, машины открытой — посередине. --}}
                <nav class="task-nav side-nav">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        @if ($title && $key !== 'work')<div class="side-nav-head">{{ $title }}</div>@endif
                        @foreach ($stacks[$key] as $st)<x-task.stack-head :stack="$st" :covers="$covers" nav :crm="$crm" :open="$st['key'] === $open" data-task-stacks-target="nav"/>@endforeach
                    @endforeach
                </nav>
                <div class="task-main">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        <section @class(['task-section', 'is-open' => collect($stacks[$key])->contains(fn ($st) => $st['key'] === $open)])>
                            @if ($title)<h2 class="list-head">{{ $title }}</h2>@endif
                            <div class="list">
                                @foreach ($stacks[$key] as $st)
                                    @php $isOpen = $st['key'] === $open; $person = $st['user'] !== null; @endphp
                                    <div @class(['task-stack', 'is-open' => $isOpen]) data-task-stacks-target="stack" data-key="{{ $st['key'] }}">
                                        <x-task.stack-head :stack="$st" :covers="$covers" :open="$isOpen" :crm="$crm"/>
                                        <div class="task-stack-body" @unless ($isOpen) hidden @endunless>
                                            @if (! $person && $st['key'] === $st['kind']->value && $st['kind']->batch())
                                                @include('tasks.batch', ['kind' => $st['kind'], 'rows' => $batches[$st['kind']->value] ?? null, 'total' => $st['count'], 'hidden' => ! $isOpen])
                                            @elseif (! $person && $crm && $st['key'] === \App\Offers\ReadLetters::STACK)
                                                {{-- Сами письма лентой (27.12.2026); живой морф фрейм не трогает — прочитанное не прыгает под пальцем. --}}
                                                <turbo-frame id="read-letters-{{ $who?->id ?? auth()->id() }}" class="read-letters block" data-turbo-permanent data-src="/?{{ http_build_query(array_filter(['view' => $view, 'who' => $who?->id, 'open' => $st['key']])) }}"><x-ui.skeleton :rows="4"/></turbo-frame>
                                            @else
                                                @if (! $person && in_array($st['key'], ['letter_pickup', 'pickup_mail'], true))<x-task.fact-replies :tasks="$st['tasks']"/>@endif
                                                <div class="task-rows">@foreach ($st['tasks'] as $task)<x-task.car-row :task="$task" :cover="$covers[$task->offer_id] ?? null" :crm="$crm" :hidden="! $isOpen" :queue="$st['key']" :sub="$person ? $task->title : ($task->snoozed() ? $task->kind->stack().($task->snooze_why ? ': '.$task->snooze_why : '') : null)"/>@endforeach</div>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
        @endif
        </div>
    </div>
    @if ($crm)<x-mail.window/>@endif
</x-ui.shell>
