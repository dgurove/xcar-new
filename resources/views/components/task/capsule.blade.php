{{-- Счётчик задач вместо логотипа CRM (15.12.2026, владелец выбрал «Стеклянную капсулу iOS 26» из макетов: «стекло понравилось!!!»;
     до того — серая капсула числа у логотипа, 13.12.2026). Стекло, как у кнопок шапки (`.header-btn`), внутри две группы, как
     сгруппированные кнопки панели iOS: просроченные — красным «!» с числом, все задачи — списком с числом; просрочки нет —
     красная группа уезжает, задач нет — лаймовая галочка. Числа — `Tasks\Counts` (`late` и `all`: открытые не тихие).
     Нажатие — «Задачи» (корень CRM). Живое обновление: `/live/badges` меняет только `<data data-task-capsule>` (`bare`, с подписью
     для диктора `data-label`), цифры сменяет `task_count_controller` — как numericText в iOS: только изменившаяся цифра, со сдвигом и размытием. --}}
@props(['wide' => false, 'bare' => false])
{{-- Числа (16.12.2026, владелец выбрал вариант А: «99+ горящих, а всего 1 — никто не понимает»): красное — просрочено, серое — все
     открытые задачи (а не «на сегодня без просроченных»), тем же на ПК и телефоне; без «99+» — до 999 настоящим числом. --}}
@php
    $me = auth()->user();
    $c = $me && \App\Support\Surface::current() === \App\Support\Surface::Crm ? \App\Tasks\Counts::of($me) : ['now' => 0, 'late' => 0, 'all' => 0];
    $all = $c['all'];
    $late = min($c['late'], $all);
    $num = fn (int $n) => $n > 999 ? '999+' : (string) $n;
    $label = \App\Tasks\Counts::words($all, $late);
@endphp
@if ($bare)
<data data-task-capsule data-task-count-target="src" value="{{ $all }}" data-late="{{ $late }}" data-label="{{ $label }}"></data>
@elseif ($wide)
{{-- ПК (16.12.2026, владелец: «не одна большая пилюля, а одна в первой строке для всех задач и другая во второй для просроченных,
     ведут в одно место»): две пилюли вровень с рядами кнопок шапки; верхняя — все задачи, нижняя — просроченные, их нет —
     гаснет, место остаётся. Ссылка для диктора — верхняя, нижняя ему не видна (то же место, число — в подписи верхней). --}}
<span data-controller="task-count" data-now="{{ $all }}" data-late="{{ $late }}" @class(['task-split', 'is-late' => $late > 0, 'is-clear' => $all === 0])>
    <data data-task-capsule data-task-count-target="src" value="{{ $all }}" data-late="{{ $late }}" data-label="{{ $label }}"></data>
    <a href="/" class="task-glass tg-pill" aria-label="{{ $label }}" data-task-count-target="link"><span class="tg-group tg-today" data-task-count-target="todayGroup"><span class="tg-sym"><x-ui.icon name="tasks" class="tg-icon tg-list"/><x-ui.icon name="done" bold class="tg-icon tg-ok"/></span><span class="tg-num" data-task-count-target="today">{{ $num($all) }}</span></span></a>
    <a href="/" class="task-glass tg-pill tg-pill-late" aria-hidden="true" tabindex="-1"><span class="tg-group tg-late" data-task-count-target="lateGroup"><x-ui.icon name="attention" class="tg-icon"/><span class="tg-num" data-task-count-target="late">{{ $num($late) }}</span></span></a>
</span>
@else
<a href="/" data-controller="task-count" data-now="{{ $all }}" data-late="{{ $late }}" aria-label="{{ $label }}" @class(['task-glass', 'is-late' => $late > 0, 'is-clear' => $all === 0])>
    <data data-task-capsule data-task-count-target="src" value="{{ $all }}" data-late="{{ $late }}" data-label="{{ $label }}"></data>
    <span class="tg-group tg-late" data-task-count-target="lateGroup"><x-ui.icon name="attention" class="tg-icon"/><span class="tg-num" data-task-count-target="late">{{ $num($late) }}</span></span>
    <span class="tg-sep" aria-hidden="true"></span>
    <span class="tg-group tg-today" data-task-count-target="todayGroup"><span class="tg-sym"><x-ui.icon name="tasks" class="tg-icon tg-list"/><x-ui.icon name="done" bold class="tg-icon tg-ok"/></span><span class="tg-num" data-task-count-target="today">{{ $num($all) }}</span></span>
</a>
@endif
