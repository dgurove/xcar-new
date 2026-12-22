{{-- Кто из наших делает дело и сколько оно висит — справа у шага «Хода сделки» и «Вывоза», как исполнитель в Jira (14.12.2026,
     владелец выбрал макет: «в jira исполнители справа»; отдельного блока задач над ходом больше нет). Срок словами («7 часов»;
     залежалось — красным), аватары исполнителей внахлёст; имена — подсказкой. `tasks` — открытые задачи этого места. --}}
@props(['tasks'])
@php
    $tasks = collect($tasks);
    $first = \App\Http\Tasks\TaskController::ordered($tasks)->first();
    $people = $tasks->flatMap(fn ($t) => $t->users)->unique('id')->values();
    [$when, $tone] = $first ? \App\Http\Tasks\TaskController::when($first) : ['', ''];
@endphp
@if ($first && $people->isNotEmpty())
    <span class="task-owner" title="{{ $first->title }}, {{ $people->pluck('name')->implode(', ') }}{{ ($due = \App\Http\Tasks\TaskController::due($first->quiet ? null : $first->due_at)) ? ', срок '.$due : '' }}">
        @if ($when !== '')<span @class(['nums', $tone === 'text-danger' ? 'text-danger' : 'text-ink-muted'])>{{ $when }}</span>@endif
        <span class="task-owner-faces">@foreach ($people->take(3) as $u)<x-ui.avatar :user="$u" :size="24"/>@endforeach</span>
    </span>
@endif
