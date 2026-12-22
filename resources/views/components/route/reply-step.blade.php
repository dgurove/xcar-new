{{-- Шаг «Письмо поставщика» в пути сделки (22.12.2026, `Workflow\Now::separate`): на месте текущего, этап маршрута ждёт следом серым, как
     «Переоценка» и «Доп. просьба». Разобрали — шаг пропал, этап снова текущий. --}}
@props(['now', 'offer', 'deal' => null, 'tasks' => []])
<div class="step step--current" data-now="{{ $now->todo }}">
    <span class="step-dot"></span>
    <div class="step-body">
        <div class="step-head step-head--plain !flex-nowrap">
            <span class="step-title min-w-0 flex-1">{{ $now->heading() }}</span>
            <x-task.owner :tasks="[$now->task]"/>
            <x-ui.more :id="'reply-more-'.$now->task->id" class="ml-auto shrink-0"><x-task.menu :tasks="$tasks" :offer="$offer"/></x-ui.more>
        </div>
        <x-route.reply-letter :now="$now" :offer="$offer" :deal="$deal"/>
        @if ($deal)<x-deal.reply-review :deal="$deal" sheet/>@endif
    </div>
</div>
