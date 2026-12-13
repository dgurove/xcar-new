{{-- Число задач у логотипа CRM (13.12.2026, владелец: «только просрочено и сегодня»): серая капсула, есть просроченные — красная.
     Обёртка есть всегда — её меняет поток `/live/badges` (`live/badges-stream`). Только сотрудникам сделок в CRM. --}}
@php
    $me = auth()->user();
    $c = $me && $me->canEditDeals() && \App\Support\Surface::current() === \App\Support\Surface::Crm ? \App\Tasks\Counts::of($me) : ['now' => 0, 'late' => 0];
@endphp
<span class="task-capsule-wrap" data-task-capsule>@if ($c['now'] > 0)<span @class(['task-capsule nums', 'is-late' => $c['late'] > 0]) title="Задачи: просрочено и сегодня">{{ $c['now'] > 99 ? '99+' : $c['now'] }}</span>@endif</span>
