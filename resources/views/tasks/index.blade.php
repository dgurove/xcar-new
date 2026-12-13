{{-- Задачи (вариант А макетов, 14.12.2026, владелец: «А, стопки и очередь; „Сейчас“ не нужно, „Команду“ не просил, „+“ бесполезный»):
     свои задачи стопками по делу — «По делу», «До сделки» (пачки — ссылкой на вкладку), «Без срока». Телефон — стопки от края до края,
     нажатие раскрывает машины (одна стопка, `?open=` — состояние в адресе, `task_stacks_controller`), «Начать по очереди» — окно первой
     машины, дальше ↑ ↓ окна и «Пропустить»; сделал — строка уходит, окно само на следующей. ПК — стопки слева, машины открытой посередине,
     окно справа. «Менеджеры» — их дела по людям. --}}
@php
    $sections = ['work' => 'По делу', 'batch' => 'До сделки', 'quiet' => 'Без срока'];
    $current = collect($stacks)->flatten(1)->first(fn ($s) => $s['kind']->value === $open);
@endphp
<x-ui.shell title="Задачи" :detail="$detail" :back="false">
    @unless ($crm)
        <x-slot:actions class="!w-auto ml-auto"><x-ui.me-menu/></x-slot:actions>
    @endunless
    <x-ui.toolbar :pills="\App\Http\Tasks\TaskController::VIEWS" :pill="$view" pill-param="view" pill-home="mine" :pill-drop="['peek', 'open']" :counts="$counts" name="tasks"/>

    <div id="list" class="mt-4" data-tasks>
        @if ($empty)
            <x-ui.empty>Задач нет</x-ui.empty>
        @elseif ($view === 'managers')
            <div class="flex flex-col gap-6">
                @foreach ($managers as $m)
                    <section class="task-list">
                        <div class="task-person">
                            <span class="relative">@if ($m['late'])<span class="badge task-person-badge">{{ $m['late'] }}</span>@endif<x-ui.avatar :user="$m['user']" :size="28"/></span>
                            <span class="min-w-0 flex-1 truncate">{{ $m['user']->name }}</span>
                            <span class="nums text-ink-dim">{{ $m['tasks']->count() }}</span>
                        </div>
                        @foreach ($m['tasks'] as $task)<x-task.car-row :task="$task" :cover="$covers[$task->offer_id] ?? null" :crm="$crm" :sub="$task->title"/>@endforeach
                    </section>
                @endforeach
            </div>
        @else
            <div class="task-board" data-controller="task-stacks" data-task-stacks-open-value="{{ $open }}">
                {{-- ПК: стопки колонкой слева, машины открытой — посередине. --}}
                <nav class="task-nav">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        @if ($key !== 'work')<div class="task-nav-head">{{ $title }}</div>@endif
                        @foreach ($stacks[$key] as $st)<x-task.stack-head :stack="$st" :covers="$covers" nav :crm="$crm" :open="$st['kind']->value === $open" data-task-stacks-target="nav"/>@endforeach
                    @endforeach
                </nav>
                <div class="task-main">
                    @foreach ($sections as $key => $title)
                        @continue(empty($stacks[$key]))
                        <section @class(['task-section', 'is-open' => collect($stacks[$key])->contains(fn ($st) => $st['kind']->value === $open)])>
                            <h2 class="list-head">{{ $title }}@if ($key === 'work') <span class="nums">{{ collect($stacks[$key])->sum('count') }}</span>@endif</h2>
                            <div class="task-list">
                                @foreach ($stacks[$key] as $st)
                                    @php $isOpen = $st['kind']->value === $open; @endphp
                                    <div @class(['task-stack', 'is-open' => $isOpen]) data-task-stacks-target="stack" data-key="{{ $st['kind']->value }}">
                                        <x-task.stack-head :stack="$st" :covers="$covers" :open="$isOpen" :crm="$crm"/>
                                        @unless ($st['kind']->batch())
                                            <div class="task-stack-body" @unless ($isOpen) hidden @endunless>
                                                {{-- ПК: заголовок открытой стопки над её машинами. --}}
                                                <div class="task-stack-top">
                                                    <h2 class="task-stack-title">{{ $st['kind']->stack() }} <span class="nums text-ink-dim">{{ $st['count'] }}</span></h2>
                                                    @php $first = $st['tasks']->first(fn ($t) => $t->offer && ! $t->quiet); @endphp
                                                    @if ($first)
                                                        <a href="{{ $crm ? \App\Support\Detail::url($first->offer->number, ['open' => $st['kind']->value]) : $first->offer->crmUrl() }}" class="btn btn-accent task-start" @if ($crm) data-turbo-frame="detail" data-turbo-prefetch="false" data-detail-link @else data-deal-sheet data-turbo="false" @endif>Начать по очереди</a>
                                                    @endif
                                                </div>
                                                <div class="task-rows">@foreach ($st['tasks'] as $task)<x-task.car-row :task="$task" :cover="$covers[$task->offer_id] ?? null" :crm="$crm" :hidden="! $isOpen" :queue="$st['kind']->value"/>@endforeach</div>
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
