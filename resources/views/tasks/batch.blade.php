{{-- Машины пачки на экране задач (16.12.2026, владелец: «Во вкладках» — «из задач перекидывает во вкладку, неудобно и непонятно»;
     «как одна задача „Заполнить N закупочных цен“»): строками стопки, машина — окном рядом, ↑ ↓ окна идут по ним. Пачка закрыта —
     фрейм пустой с адресом в `data-src`, `task_stacks_controller` грузит его по раскрытию (`TaskController` отвечает этим же куском);
     открыта (`?open=`) или живое обновление — строки сразу. Длинная (вся «Без подтверждений») — сотнями, «Ещё» перегружает фрейм и
     кладёт `more` в адрес страницы: перечитанная страница рисует столько же. --}}
@php
    // Тот же экран («Мои» или сотрудник в «Сотрудниках»), раскрыта эта пачка.
    $base = array_filter(['view' => request()->query('view'), 'who' => request()->query('who'), 'open' => $kind->value], fn ($v) => is_string($v) && $v !== '');
    $src = '/?'.http_build_query($base + ['batch' => $kind->value]);
    $shown = $rows?->count() ?? 0;
    $rest = $rows === null ? 0 : max(0, $total - $shown);
@endphp
<turbo-frame id="batch-{{ $kind->value }}" class="task-rows" @if ($rows === null) data-src="{{ $src }}" @endif>
    @foreach ($rows ?? [] as $r)<x-task.car-row :offer="$r['offer']" :tx="$r['tx']" :since="$r['since']" :cover="$r['offer'] ? ($covers[$r['offer']->id] ?? null) : null" :crm="$crm" :hidden="$hidden ?? false" :queue="$kind->value"/>@endforeach
    @if ($rest > 0)
        <div class="row task-more"><a href="{{ $src }}&more={{ $shown + \App\Http\Tasks\TaskController::BATCH_PAGE }}" class="btn btn-quiet" data-turbo-frame="batch-{{ $kind->value }}" data-turbo-action="replace">Ещё {{ min($rest, \App\Http\Tasks\TaskController::BATCH_PAGE) }}, осталось {{ $rest }}</a></div>
    @endif
</turbo-frame>
