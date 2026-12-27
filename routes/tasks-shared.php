<?php

use App\Http\Tasks\TaskActionController;
use App\Http\Tasks\TaskController;
use Illuminate\Support\Facades\Route;

// Задачи одним куском на два хоста (13.12.2026): главная crm.xcar.ru и первая вкладка XCAR Tasks (tasks.xcar.ru). Подключают
// `routes/crm.php` и `routes/tasks.php` внутри своей группы `domain` + `auth`.
Route::get('/', [TaskController::class, 'index'])->name('tasks.home');
Route::middleware('ability:canEditDeals')->group(function () {
    Route::post('/tasks', [TaskActionController::class, 'create']);
    // «Ответить по факту» пачкой (27.12.2026, `Offers\FactReplies`).
    Route::post('/tasks/letters', [TaskActionController::class, 'letters']);
    Route::post('/tasks/{task}/pass', [TaskActionController::class, 'pass'])->whereNumber('task');
    Route::post('/tasks/{task}/snooze', [TaskActionController::class, 'snooze'])->whereNumber('task');
    Route::post('/tasks/{task}/done', [TaskActionController::class, 'done'])->whereNumber('task');
    Route::post('/tasks/{task}/cancel', [TaskActionController::class, 'cancel'])->whereNumber('task');
});
