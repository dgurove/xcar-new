<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// XCAR Tasks (29.11.2026, начальник: «отдельное приложение для уведомлений на tasks.xcar.ru», потом — список задач; владелец:
// «пусть пользуются и менеджеры, и сотрудники») — лента уведомлений своим приложением, вид по человеку (`Notifications\TasksView`):
// сотруднику — лента CRM, менеджеру — сайта. Свой здесь только корень: лента, профиль и настройки уведомлений — общие пути
// `account` (`ResolveSurface::TASKS_SHARED`). Сделку уведомления открывает шторка поверх ленты (`x-ui.deal-sheet`): в ней
// страница CRM или сайта; `?notice=` (ссылка пуша) открывает её сразу.
Route::domain(config('xcar.tasks_host'))->middleware('auth')->get('/', fn (Request $request) => redirect('/account/notifications'.(($qs = http_build_query($request->only('notice'))) ? '?'.$qs : '')));

// На хосте уведомлений ничего, кроме ленты и общих путей.
Route::domain(config('xcar.tasks_host'))->group(function () {
    Route::fallback(fn () => abort(404));
});
