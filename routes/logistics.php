<?php

use App\Http\Admin\ReferenceController;
use App\Http\Cabinet\InviteController;
use App\Http\Logistics\ClientController;
use App\Http\Logistics\DepotController;
use App\Http\Logistics\ContractorController;
use App\Http\Logistics\DocumentController;
use App\Http\Logistics\MoneyController;
use App\Http\Logistics\OrderController;
use App\Http\Logistics\TransportController;
use App\Http\Logistics\TripController;
use App\Http\PeopleController;
use App\Http\SearchController;
use App\Http\SearchRecentController;
use Illuminate\Support\Facades\Route;

// Logistics XCAR (10.10.2026; вывоз целиком — с 17.10.2026) — свой хост того же приложения. Вход общий; пускает
// `canLogistics` (админ, логист, наши люди, исполнители логиста, менеджеры с поручениями, модератор — документы).
// Лендинга нет: `/` — в вывоз (модератору — в документы).
Route::domain(config('xcar.logistics_host'))->get('/', fn () => redirect(auth()->user()?->isModerator() && ! auth()->user()->isAdmin() ? '/documents' : '/transports'));

Route::domain(config('xcar.logistics_host'))->middleware(['auth', 'ability:canLogistics'])->group(function () {
    // «Горит» — срок обязывающего (19.10.2026): тот же экран, что в CRM, строка ведёт в задачу вывоза.
    Route::get('/alarms', [\App\Http\Admin\AlarmController::class, 'index'])->middleware('ability:leadsLogistics');
    Route::get('/search', SearchController::class);
    // История поиска (18.12.2026, `Search\Recent`): запомнить по ходу работы, смахнуть строку, «Очистить».
    Route::post('/search/recents', [SearchRecentController::class, 'store'])->middleware('throttle:120,1');
    Route::delete('/search/recents', [SearchRecentController::class, 'clear']);
    Route::delete('/search/recents/{recent}', [SearchRecentController::class, 'destroy']);
    // «+ Новый исполнитель / заказчик / логист / сотрудник» в шторке выбора (18.10.2026).
    Route::post('/people', [PeopleController::class, 'store']);
    // Паспорт сотрудника и исполнителя вывоза (06.12.2026, `Users\PersonPassport`): шторка и скан, как у покупателя в CRM.
    Route::put('/people/{user}/passport', [PeopleController::class, 'passport'])->whereNumber('user');
    Route::post('/parties/{party}/passport/{page}', [\App\Http\Cabinet\PassportScanController::class, 'upload'])->whereIn('page', ['main', 'reg'])->middleware('throttle:30,1');
    Route::get('/parties/{party}/passport/live', [\App\Http\Cabinet\PassportScanController::class, 'live']);
    Route::post('/parties/{party}/passport/read', [\App\Http\Cabinet\PassportScanController::class, 'read'])->middleware('throttle:10,1');
    Route::post('/parties/{party}/passport/{page}/rotate', [\App\Http\Cabinet\PassportScanController::class, 'rotate'])->whereIn('page', ['main', 'reg'])->middleware('throttle:30,1');
    Route::get('/parties/{party}/passport.pdf', [\App\Http\Cabinet\PassportScanController::class, 'pdf']);
    Route::post('/people/credentials-mail/{token}', [\App\Http\PeopleMailController::class, 'credentials']);
    Route::post('/people/{user}/password-link-mail', [\App\Http\PeopleMailController::class, 'passwordLink']);
    Route::get('/transports', [TransportController::class, 'index']);
    // Заявки логиста от своих заказчиков (18.10.2026): форма, правка, отметки денег.
    Route::get('/transports/new', [OrderController::class, 'create']);
    Route::post('/transports', [OrderController::class, 'store']);
    Route::get('/transports/{transport}/edit', [OrderController::class, 'edit'])->whereNumber('transport');
    Route::put('/transports/{transport}', [OrderController::class, 'update'])->whereNumber('transport');
    Route::post('/transports/{transport}/paid', [OrderController::class, 'paid'])->whereNumber('transport');
    // Стоянки логиста (18.10.2026): промежуточные точки вывоза.
    Route::get('/depots', [DepotController::class, 'index']);
    Route::post('/depots', [DepotController::class, 'store']);
    Route::put('/depots/{depot}', [DepotController::class, 'update'])->whereNumber('depot');
    Route::post('/depots/{depot}/archive', [DepotController::class, 'archive'])->whereNumber('depot');
    Route::get('/clients', [ClientController::class, 'index']);
    Route::post('/clients', [ClientController::class, 'store']);
    Route::put('/clients/{client}', [ClientController::class, 'update'])->whereNumber('client');
    Route::post('/clients/{client}/archive', [ClientController::class, 'archive'])->whereNumber('client');
    Route::get('/reference/clients', [ClientController::class, 'search']);
    Route::post('/reference/clients', [ClientController::class, 'quick']);
    // Справочник машин для формы заявки — тот же, что в CRM и на парковке.
    Route::post('/reference/car-text', [ReferenceController::class, 'carText']);
    Route::get('/reference/brands', [ReferenceController::class, 'brands']);
    // Город «Куда везти» — тот же справочник ОКТМО, что в CRM и на парковке.
    Route::get('/reference/settlements', [ReferenceController::class, 'settlements']);
    Route::post('/reference/brands', [ReferenceController::class, 'createBrand']);
    Route::get('/reference/models', [ReferenceController::class, 'models']);
    Route::post('/reference/models', [ReferenceController::class, 'createModel']);
    Route::get('/transports/{transport}', [TransportController::class, 'show'])->whereNumber('transport');
    // Письма машины в окне вывоза (01.12.2026): окно писем и ответ — те же двери, что в CRM и XCAR Mail.
    require __DIR__.'/mail-shared.php';
    Route::get('/offers/{offer}/letters', [\App\Http\Admin\MailController::class, 'offerLetters'])->middleware(['ability:canCrmMail', 'offer.edit']);
    Route::post('/transports/{transport}/letter-done', [TransportController::class, 'letterDone'])->whereNumber('transport');
    // Поиск нашёл машину без вывоза (01.12.2026) — «Завести вывоз» ведущим.
    Route::post('/transports/open/{offer}', [TransportController::class, 'open']);
    Route::put('/transports/executor', [TransportController::class, 'executorMany']);
    Route::post('/transports/cancel', [TransportController::class, 'cancelMany']);
    Route::put('/transports/backdate', [TransportController::class, 'backdateMany']);
    Route::put('/transports/{transport}/executor', [TransportController::class, 'executor']);
    Route::post('/transports/{transport}/auction', [TransportController::class, 'auction']);
    Route::post('/transports/{transport}/cdek', [TransportController::class, 'cdek']);
    Route::put('/transports/{transport}/logist', [TransportController::class, 'logist']);
    // Маршрут из отрезков (20.10.2026): «+ Стоянка» делит отрезок, «×» у стоянки — склеивает.
    Route::post('/transports/{transport}/stops', [TransportController::class, 'stop']);
    Route::delete('/transports/{transport}/stop', [TransportController::class, 'unstop']);
    Route::put('/transports/{transport}/stop', [TransportController::class, 'replaceStop']);
    Route::post('/transports/{transport}/stops/order', [TransportController::class, 'reorderStops']);
    Route::post('/transports/{transport}/call', [TransportController::class, 'call']);
    Route::post('/transports/{transport}/missed', [TransportController::class, 'missed']);
    Route::post('/transports/{transport}/docs', [TransportController::class, 'docs']);
    Route::post('/transports/{transport}/docs/received', [TransportController::class, 'received']);
    Route::post('/transports/{transport}/media', [TransportController::class, 'upload']);
    Route::post('/transports/{transport}/media/order', [TransportController::class, 'order']);
    Route::post('/transports/{transport}/media/{media}/rotate', [TransportController::class, 'rotate']);
    Route::delete('/transports/{transport}/media/{media}', [TransportController::class, 'destroyMedia']);
    // Фото и документы машины: глаз «кто видит» (кадр — `photos#hide`, документ — кнопка в строке).
    Route::post('/transports/{transport}/files/{media}/hide', [TransportController::class, 'fileEye']);
    Route::post('/transports/{transport}/files/{media}/eye', [TransportController::class, 'fileEye']);
    Route::patch('/transports/{transport}/files/{media}', [TransportController::class, 'renameFile']);
    Route::delete('/transports/{transport}/files/{media}', [TransportController::class, 'destroyFile']);
    Route::post('/transports/{transport}/papers', [TransportController::class, 'paper']);
    Route::put('/transports/{transport}/details', [TransportController::class, 'details']);
    Route::post('/transports/{transport}/pickup', [TransportController::class, 'pickup']);
    Route::post('/transports/{transport}/deliver', [TransportController::class, 'deliver']);
    Route::post('/transports/{transport}/back', [TransportController::class, 'back']);
    Route::put('/transports/{transport}/route', [TransportController::class, 'route']);
    Route::post('/transports/{transport}/cancel', [TransportController::class, 'cancel']);
    Route::post('/transports/{transport}/backdate', [TransportController::class, 'backdate']);
    Route::get('/documents', [DocumentController::class, 'index']);

    Route::middleware('ability:managesContractors')->group(function () {
        Route::get('/contractors', [ContractorController::class, 'index']);
        Route::post('/contractors/invites', [ContractorController::class, 'invite']);
        Route::post('/contractors/{user}/password', [ContractorController::class, 'password'])->whereNumber('user');
        Route::post('/contractors/invites/{invite}/off', [InviteController::class, 'disable']);
        Route::post('/contractors/invites/{invite}/mail', [InviteController::class, 'mail']);
        Route::post('/contractors/invites/{invite}/on', [InviteController::class, 'enable']);
        Route::put('/contractors/{user}', [ContractorController::class, 'update'])->whereNumber('user');
        Route::post('/contractors/{user}/revoke', [ContractorController::class, 'revoke'])->whereNumber('user');
    });
    // Выплаты исполнителям — админу и логисту (26.11.2026: «Исполнители» с того дня и модератору, деньги — нет).
    Route::middleware('ability:paysContractors')->group(function () {
        Route::get('/money', [MoneyController::class, 'index']);
        Route::put('/money/{user}/party', [MoneyController::class, 'party'])->whereNumber('user');
        Route::post('/money/paid', [MoneyController::class, 'paid']);
    });
});

// Страница задачи для исполнителя без входа (18.10.2026): ссылка из «Отправить исполнителю».
Route::domain(config('xcar.logistics_host'))->prefix('/trip/{code}')->middleware('throttle:trip')->group(function () {
    Route::get('/', [TripController::class, 'show']);
    Route::get('/files/{media}', [TripController::class, 'file']);
    Route::post('/call', [TripController::class, 'call']);
    Route::post('/missed', [TripController::class, 'missed']);
    Route::post('/received', [TripController::class, 'received']);
    Route::post('/pickup', [TripController::class, 'pickup']);
    Route::post('/deliver', [TripController::class, 'deliver']);
    Route::post('/media', [TripController::class, 'upload']);
    Route::post('/media/order', [TripController::class, 'order']);
    Route::post('/media/{media}/rotate', [TripController::class, 'rotate']);
    Route::delete('/media/{media}', [TripController::class, 'destroyMedia']);
});

// На хосте логистики ничего, кроме логистики и входа.
Route::domain(config('xcar.logistics_host'))->group(function () {
    Route::fallback(fn () => abort(404));
});
