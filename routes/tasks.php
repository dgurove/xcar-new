<?php

use Illuminate\Support\Facades\Route;

// XCAR Tasks (29.11.2026, начальник: «отдельное приложение для уведомлений на tasks.xcar.ru», потом — список задач; владелец:
// «пусть пользуются и менеджеры, и сотрудники»). С 13.12.2026 — таб-бар «Задачи» и «Уведомления»: корень — задачи (кусок
// `routes/tasks-shared.php`, тот же, что главная CRM), лента, профиль и настройки — общие пути `account`
// (`ResolveSurface::TASKS_SHARED`). Сотруднику строка открывает машину шторкой страницы CRM, менеджеру — его сделку на сайте;
// `?notice=` — лента с открытым уведомлением (прежние пуши).
Route::domain(config('xcar.tasks_host'))->middleware('auth')->group(function () {
    require __DIR__.'/tasks-shared.php';
});

// На хосте задач ничего, кроме задач, ленты и общих путей.
Route::domain(config('xcar.tasks_host'))->group(function () {
    Route::fallback(fn () => abort(404));
});
