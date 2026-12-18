<?php

use App\Http\Admin\MailTemplateController;
use App\Http\Admin\ReferenceController;
use App\Http\Admin\UserController;
use App\Http\Cabinet\InviteController;
use App\Http\Cars\CarFieldController;
use App\Http\Mail\AttachController;
use App\Http\Mail\ScanController;
use App\Http\Park\ActController;
use App\Http\Park\ActWindowController;
use App\Http\Park\LogisticsController;
use App\Http\Park\MailController;
use App\Http\Park\MoneyController;
use App\Http\Park\PartyController;
use App\Http\Park\PassController;
use App\Http\Park\ReportController;
use App\Http\Park\RequestController;
use App\Http\Park\TariffController;
use App\Http\Park\VehicleController;
use App\Http\Park\VehicleInvoiceController;
use App\Http\Park\VendorContactController;
use App\Http\Park\VendorController;
use App\Http\Park\YardController;
use App\Http\SearchController;
use App\Http\SearchRecentController;
use App\Http\Site\LandingController;
use App\Http\Site\ShareController;
use Illuminate\Support\Facades\Route;

// Первый экран для страховых и лизинга; вошедшего и установленное приложение уводит в заявки.
Route::domain(config('xcar.park_host'))->get('/', [LandingController::class, 'park']);

// Стоянка — свой хост того же приложения. Вход общий; пускает раздел «park».
Route::domain(config('xcar.park_host'))->middleware(['auth', 'section:park'])->group(function () {
    // Поиск в шапке: ТС своего города, «Из писем», деньги и письма — по правам (`Search\Search::for`).
    Route::get('/search', SearchController::class);
    // История поиска (18.12.2026, `Search\Recent`): запомнить по ходу работы, смахнуть строку, «Очистить».
    Route::post('/search/recents', [SearchRecentController::class, 'store'])->middleware('throttle:120,1');
    Route::delete('/search/recents', [SearchRecentController::class, 'clear']);
    Route::delete('/search/recents/{recent}', [SearchRecentController::class, 'destroy']);
    Route::get('/requests', [RequestController::class, 'index']);

    Route::get('/requests/new', [RequestController::class, 'create']);
    // Из писем: та же почта с вшитой выборкой «надо завести»; «Завести» ведёт в разбор письма `/requests/new`.
    Route::get('/requests/from-mail', [MailController::class, 'fromMail']);
    Route::post('/requests/from-mail/{candidate}/decline', [MailController::class, 'decline']);
    Route::post('/requests/from-mail/{candidate}/restore', [MailController::class, 'restoreChain']);
    Route::get('/requests/from-mail/{candidate}/letters', [MailController::class, 'candidateLetters']);
    // Читалка «Завести» в разборе письма: документы читаются сами по порядку, поля заполняются по ходу (x-mail.reader).
    Route::get('/requests/from-mail/{candidate}/scan/live', [ScanController::class, 'readerLive']);
    Route::post('/requests/from-mail/{candidate}/scan/read', [ScanController::class, 'readerRead']);
    Route::post('/requests/from-mail/{candidate}/scan/stop', [ScanController::class, 'readerStop']);
    Route::post('/requests/from-mail/{candidate}/scan/reject', [ScanController::class, 'readerReject']);
    Route::post('/requests', [RequestController::class, 'store']);
    Route::get('/requests/{req}', [RequestController::class, 'show']);
    Route::post('/requests/{req}/intake', [RequestController::class, 'intake']);
    Route::post('/requests/{req}/release', [RequestController::class, 'release']);
    Route::post('/requests/{req}/refuse', [RequestController::class, 'refuse'])->middleware('ability:parkHandles');
    // Осмотр (13.11.2026): «Осмотрели» закрывает заявку, «Договорились на …» — дата осмотра.
    Route::post('/requests/{req}/inspected', [RequestController::class, 'inspected']);
    Route::post('/requests/{req}/plan', [RequestController::class, 'plan']);
    // Стоянка из строки заявки (11.11.2026): шторка «Переставить» / «Указать парковку» / «Парковка приёма» (`x-park.request-place`).
    Route::get('/requests/{req}/place', [RequestController::class, 'place']);
    Route::post('/requests/{req}/place', [RequestController::class, 'savePlace']);

    Route::get('/cars', [VehicleController::class, 'index']);
    Route::get('/cars/export', [VehicleController::class, 'export'])->middleware('ability:parkMoney');
    // Сохранённые фильтры окна «Фильтр» «Наличия» (02.12.2026) — те же, что в CRM, только свои.
    Route::post('/cars/filters', [\App\Http\Admin\SavedFilterController::class, 'store']);
    Route::patch('/cars/filters/{filter}', [\App\Http\Admin\SavedFilterController::class, 'update'])->whereNumber('filter');
    Route::delete('/cars/filters/{filter}', [\App\Http\Admin\SavedFilterController::class, 'destroy'])->whereNumber('filter');
    Route::get('/cars/{vehicle}', [VehicleController::class, 'show']);
    Route::get('/cars/{vehicle}/letters', [VehicleController::class, 'letters']);
    // «Поделиться» ТС — админам и всем людям парковки (02.11.2026, `User::sharesPark`).
    Route::match(['get', 'post'], '/cars/{vehicle}/pdf', [ShareController::class, 'vehiclePdf']);
    Route::get('/cars/{vehicle}/share-photos', [ShareController::class, 'vehiclePhotos']);
    Route::get('/cars/{vehicle}/photo/{media}', [ShareController::class, 'vehiclePhoto'])->whereNumber('media');
    Route::post('/cars/{vehicle}/photos/warm', [ShareController::class, 'vehicleWarm'])->middleware('throttle:240,1');
    Route::post('/cars/{vehicle}/zip', [ShareController::class, 'vehicleZip']);
    Route::post('/share/error', [ShareController::class, 'report'])->middleware('throttle:30,1');
    // Кадры письма прикрепляются: строка хода и ряд «От страховой», пока ImportThreadFiles идёт (attach_controller).
    Route::get('/cars/{vehicle}/attach', [AttachController::class, 'vehicle']);
    Route::put('/cars/{vehicle}', [VehicleController::class, 'update'])->middleware('park.manage');
    // «В логистику» (10.10.2026): перевозка ТС — на logistics.xcar.ru.
    Route::post('/cars/{vehicle}/logistics', [LogisticsController::class, 'store'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/media', [VehicleController::class, 'upload']);
    Route::post('/cars/{vehicle}/media/order', [VehicleController::class, 'reorder']);
    // Глаз — показ кадра в продаже: это продажа, только админу. Поворот и удаление — всем людям парковки.
    Route::post('/cars/{vehicle}/media/visibility', [VehicleController::class, 'visibility'])->middleware('ability:isAdmin');
    Route::post('/cars/{vehicle}/media/{media}/hide', [VehicleController::class, 'hideMedia'])->middleware('ability:isAdmin');
    Route::post('/cars/{vehicle}/media/{media}/rotate', [VehicleController::class, 'rotateMedia'])->middleware('park.manage');
    Route::delete('/cars/{vehicle}/media/{media}', [VehicleController::class, 'destroyMedia'])->middleware('park.manage');
    // Переименовать документ (13.11.2026, Сергей): всем людям парковки, как добавить; удалить — управляющему.
    Route::patch('/cars/{vehicle}/media/{media}', [VehicleController::class, 'renameMedia']);
    Route::post('/cars/{vehicle}/media/{media}/scan', [VehicleController::class, 'scanMedia']);
    Route::post('/cars/{vehicle}/note', [VehicleController::class, 'note']);
    // Отчёт о приёме вендору: письмо из формы и «Уже отправили» (12.10.2026).
    // Окно действия (x-park.act-window): шаги приёма, выдачи и письма вендору; приём и выдача без заявки заводят её сами.
    Route::get('/cars/{vehicle}/window/{step}', [ActWindowController::class, 'show'])->where('step', 'intake|release|report|done');
    Route::post('/cars/{vehicle}/intake', [RequestController::class, 'intakeCar']);
    Route::post('/cars/{vehicle}/release', [RequestController::class, 'releaseCar']);
    Route::post('/cars/{vehicle}/report', [ReportController::class, 'store']);
    Route::post('/cars/{vehicle}/report/file', [ReportController::class, 'file']);
    Route::post('/cars/{vehicle}/report/pdf', [ReportController::class, 'pdf']);
    Route::post('/cars/{vehicle}/report/{report}/retry', [ReportController::class, 'retry']);
    Route::post('/cars/{vehicle}/report-sent', [ReportController::class, 'sent'])->middleware('ability:parkHandles');
    // Спорное поле машины — выбрать вариант источника или оставить (`Cars\Sources`); фото — «Это документ».
    Route::post('/cars/{vehicle}/fields/{field}', [CarFieldController::class, 'vehicle'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/as-document', [CarFieldController::class, 'vehicleDocument'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/letters/{message}/done', [VehicleController::class, 'letterDone']);
    Route::post('/cars/{vehicle}/docs', [VehicleController::class, 'doc']);
    Route::post('/cars/{vehicle}/docs/{doc}', [VehicleController::class, 'doc']);
    Route::post('/cars/{vehicle}/sell', [VehicleController::class, 'sell'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/unsell', [VehicleController::class, 'unsell'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/cancel', [VehicleController::class, 'cancel'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/sold', [VehicleController::class, 'sold'])->middleware('ability:parkHandles');
    // Выдача по QR: проверка кода при выдаче, подтверждение покупателя, ссылка страховой ещё раз.
    // Выдача по QR — и приёмщику (27.10.2026): проверка кода, подтверждение покупателя, ссылка страховой ещё раз.
    Route::post('/cars/{vehicle}/pass-check', [PassController::class, 'check'])->middleware(['ability:parkHandles', 'throttle:60,1']);
    Route::post('/cars/{vehicle}/buyer/confirm', [PassController::class, 'confirm'])->middleware('ability:parkHandles');
    Route::post('/cars/{vehicle}/buyer/reject', [PassController::class, 'reject'])->middleware('ability:parkHandles');
    Route::post('/cars/{vehicle}/pickup-link', [PassController::class, 'link'])->middleware(['ability:parkHandles', 'throttle:5,1']);
    Route::post('/cars/{vehicle}/pickup-link/create', [PassController::class, 'create'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/pickup-link/renew', [PassController::class, 'renew'])->middleware(['park.manage', 'throttle:5,1']);
    Route::delete('/cars/{vehicle}', [VehicleController::class, 'destroy'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/move', [VehicleController::class, 'move']);
    Route::post('/cars/{vehicle}/swap', [VehicleController::class, 'swap']);
    Route::post('/cars/{vehicle}/rate', [VehicleController::class, 'rate'])->middleware('ability:parkMoney');
    Route::post('/cars/{vehicle}/transfer', [VehicleController::class, 'transfer'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/city', [VehicleController::class, 'city']);
    Route::post('/cars/{vehicle}/yard', [VehicleController::class, 'yard']);
    Route::post('/cars/{vehicle}/dates', [VehicleController::class, 'dates'])->middleware('ability:parkDates');
    Route::post('/cars/{vehicle}/pickup', [VehicleController::class, 'pickup'])->middleware('ability:parkDates');
    Route::post('/cars/{vehicle}/restore', [VehicleController::class, 'restore'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/undo-intake', [VehicleController::class, 'undoIntake'])->middleware('park.manage');
    Route::post('/cars/{vehicle}/undo-release', [VehicleController::class, 'undoRelease'])->middleware('park.manage');
    Route::get('/cars/{vehicle}/invoices/new', [VehicleInvoiceController::class, 'create'])->middleware('ability:parkMoney');
    Route::post('/cars/{vehicle}/invoices', [VehicleInvoiceController::class, 'store'])->middleware('ability:parkMoney');
    Route::post('/cars/{vehicle}/charges', [VehicleInvoiceController::class, 'charge'])->middleware('ability:parkMoney');
    Route::delete('/cars/{vehicle}/charges/{charge}', [VehicleInvoiceController::class, 'uncharge'])->middleware('ability:parkMoney');

    // Деньги — управляющему и админу, не приёмщику (`User::parkMoney`): счета, долги, закрытие месяца, реквизиты плательщиков.
    Route::middleware('ability:parkMoney')->group(function () {
        // «Разобрать правки» страховой к отчёт-акту (04.12.2026, `ReportCorrections`).
        Route::get('/money/corrections/{message}', [\App\Http\Park\CorrectionsController::class, 'show'])->whereNumber('message');
        Route::post('/money/corrections/{message}', [\App\Http\Park\CorrectionsController::class, 'apply'])->whereNumber('message');
        Route::get('/money', [MoneyController::class, 'index']);
        Route::get('/money/debts', [MoneyController::class, 'debts']);
        Route::get('/money/closing', [MoneyController::class, 'closing']);
        // Документ на всю страницу: то же, что карточка, и все ТС с датами и актами для сверки.
        Route::get('/money/closing/{key}', [MoneyController::class, 'closingPage'])->where('key', '(i\d+|d\d{6}-[A-Za-z0-9_-]+)');
        // Переписка по документу месяца — окно писем (09.11.2026).
        Route::get('/money/closing/{key}/letters', [MoneyController::class, 'closingLetters'])->where('key', '(i\d+|d\d{6}-[A-Za-z0-9_-]+)');
        // «Текст счёта» (17.11.2026): номер и дата акта, основание, строка — черновику и записанному.
        Route::post('/money/closing/{key}/text', [MoneyController::class, 'closingText'])->where('key', '(i\d+|d\d{6}-[A-Za-z0-9_-]+)');
        // Убрать ТС из документа месяца и вернуть (`ClosingHolds`, 17.12.2026).
        Route::match(['post', 'delete'], '/money/closing/{key}/hold', [MoneyController::class, 'closingHold'])->where('key', '(i\d+|d\d{6}-[A-Za-z0-9_-]+)');
        // Живой документ месяца: счёт и акт на лету, «Отправили сами» фиксирует (письмом — `/mail/new?closing=`).
        Route::get('/money/draft', [MoneyController::class, 'draft']);
        Route::get('/money/draft/pdf', [MoneyController::class, 'draftPdf']);
        Route::get('/money/draft/act', [MoneyController::class, 'draftAct']);
        // Те же файлы ключом строки в пути: у шторки документов вкладка — путь, и файлы разных строк не склеиваются.
        Route::get('/money/draft/{key}/pdf', [MoneyController::class, 'draftPdf'])->where('key', 'd\d{6}-[A-Za-z0-9_-]+');
        Route::get('/money/draft/{key}/act', [MoneyController::class, 'draftAct'])->where('key', 'd\d{6}-[A-Za-z0-9_-]+');
        Route::post('/money/draft/fix', [MoneyController::class, 'fix']);
        // Реквизиты плательщиков — и управляющему (только парковки, без наших — PartyController::guard).
        Route::get('/money/parties', [PartyController::class, 'index']);
        Route::post('/money/parties', [PartyController::class, 'store']);
        Route::put('/money/parties/{party}', [PartyController::class, 'update']);
        Route::delete('/money/parties/{party}', [PartyController::class, 'destroy']);
        Route::get('/money/invoices/{invoice}', [MoneyController::class, 'show']);
        Route::get('/money/invoices/{invoice}/pdf', [MoneyController::class, 'file']);
        Route::get('/money/invoices/{invoice}/print', [MoneyController::class, 'print']);
        Route::get('/money/invoices/{invoice}/act', [MoneyController::class, 'act']);
        Route::get('/money/invoices/{invoice}/acts', [MoneyController::class, 'acts']);
        Route::put('/money/invoices/{invoice}', [MoneyController::class, 'update']);
        Route::post('/money/invoices/{invoice}/payments', [MoneyController::class, 'pay']);
        Route::get('/money/invoices/{invoice}/payments/{payment}/slip', [MoneyController::class, 'slip']);
        Route::delete('/money/invoices/{invoice}/payments/{payment}', [MoneyController::class, 'unpay']);
        Route::post('/money/invoices/{invoice}/void', [MoneyController::class, 'void']);
    });

    Route::get('/reference/cars', [VehicleController::class, 'suggest']);
    Route::get('/reference/twins', [VehicleController::class, 'twins']);
    Route::get('/reference/vin', [ReferenceController::class, 'vin']);
    Route::post('/reference/car-text', [ReferenceController::class, 'carText']);
    Route::get('/reference/vendors', [ReferenceController::class, 'vendors']);
    Route::get('/reference/brands', [ReferenceController::class, 'brands']);
    Route::get('/reference/settlements', [ReferenceController::class, 'settlements']);
    Route::get('/reference/models', [ReferenceController::class, 'models']);
    Route::post('/reference/brands', [ReferenceController::class, 'createBrand']);
    Route::post('/reference/settlements', [ReferenceController::class, 'createSettlement']);
    Route::post('/reference/models', [ReferenceController::class, 'createModel']);
    Route::get('/acts/{vehicle}/{kind}', [ActController::class, 'show'])->where('kind', 'intake|release|contract|handover');

    // Раздел «Парковки» — тому, у кого их больше одной (`User::seesYards`): управляющему Питера его нет.
    Route::get('/yards', [YardController::class, 'index'])->middleware('ability:seesYards');
    // Схема парковки: смотреть и ставить ТС на места — всем людям парковки (и управляющему одной парковки, мимо
    // `seesYards`); ряды и места правят администратор и управляющие (`editsYardPlan`).
    Route::get('/yards/{yard}/plan', [YardController::class, 'plan']);
    Route::get('/yards/{yard}/plan/edit', [YardController::class, 'edit'])->middleware('ability:editsYardPlan');
    Route::put('/yards/{yard}/plan', [YardController::class, 'save'])->middleware('ability:editsYardPlan');
    // Вендоры людям парковки — смотреть карточку и править контакты (кому слать отчёты и счета); тарифы — `parkMoney`, всё прочее — админу.
    Route::middleware('park.manage')->group(function () {
        Route::get('/vendors', [VendorController::class, 'index']);
        Route::get('/vendors/{vendor}', [VendorController::class, 'show']);
        Route::post('/vendors/{vendor}/contacts', [VendorContactController::class, 'store']);
        Route::put('/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'update']);
        Route::delete('/vendors/{vendor}/contacts/{contact}', [VendorContactController::class, 'destroy']);
        // Шаблоны писем парковки — готовые ответы в окне ответа (02.11.2026): правят сами люди парковки.
        Route::get('/templates', [MailTemplateController::class, 'index']);
        Route::get('/templates/new', [MailTemplateController::class, 'create']);
        Route::post('/templates', [MailTemplateController::class, 'store']);
        Route::get('/templates/{template}', [MailTemplateController::class, 'edit'])->whereNumber('template');
        Route::put('/templates/{template}', [MailTemplateController::class, 'update'])->whereNumber('template');
        Route::delete('/templates/{template}', [MailTemplateController::class, 'destroy'])->whereNumber('template');
    });
    // Настройки парковки — администратору парковки: правка парковок, вендоров (условия, ставки, договор, адреса), прайс, люди.
    Route::middleware('ability:isParkAdmin')->group(function () {
        // Люди парковки — тот же экран, что в CRM (31.10.2026): список, страница человека с «Активностью», шторка «Изменить».
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users/invites', [UserController::class, 'parkInvite']);
        Route::post('/users/invites/{invite}/off', [InviteController::class, 'disable']);
        Route::post('/users/invites/{invite}/mail', [InviteController::class, 'mail']);
        Route::post('/users/invites/{invite}/on', [InviteController::class, 'enable']);
        Route::get('/users/{user}', [UserController::class, 'show'])->whereNumber('user');
        Route::put('/users/{user}', [UserController::class, 'update'])->whereNumber('user');
        Route::post('/users/{user}/revoke', [UserController::class, 'revokePark'])->whereNumber('user');
        Route::post('/users/{user}/password', [UserController::class, 'passwordLink'])->whereNumber('user');
        Route::post('/users/{user}/impersonate', [UserController::class, 'impersonate'])->whereNumber('user');
        Route::post('/yards', [YardController::class, 'store']);
        Route::put('/yards/{yard}', [YardController::class, 'update']);
        Route::delete('/yards/{yard}', [YardController::class, 'destroy']);
        // Вендоры и прайс — на парковке (с 24.09.2026); прежний адрес /clients — 301.
        Route::get('/clients', fn () => redirect('/vendors', 301));
        Route::post('/vendors', [VendorController::class, 'store']);
        Route::put('/vendors/{vendor}', [VendorController::class, 'update']);
        Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy']);
        Route::post('/vendors/{vendor}/contract', [VendorController::class, 'contract']);
        Route::delete('/vendors/{vendor}/contract', [VendorController::class, 'dropContract']);
        Route::post('/tariffs/ladder', [TariffController::class, 'save']);
        Route::get('/tariffs', [TariffController::class, 'index']);
    });

    // Почта парковки разделом — всем людям парковки (`park.manage`), и приёмщику с 30.10.2026.
    Route::get('/mail', [MailController::class, 'index'])->middleware('park.manage');
    Route::get('/mail/new', [MailController::class, 'compose']);
    Route::post('/mail', [MailController::class, 'send']);
    Route::post('/mail/file', [MailController::class, 'file']);
    Route::post('/mail/file/pdf', [MailController::class, 'filePdf']);
    Route::get('/mail/addresses', [MailController::class, 'addresses']);
    // «Проверить почту» стоит и на «Из писем» — у заявок он без раздела «Почта».
    Route::post('/mail/sync', [MailController::class, 'sync']);
    Route::get('/mail/attachments/{attachment}', [MailController::class, 'attachment']);
    Route::post('/mail/messages/{message}/flag', [MailController::class, 'flag']);
    // «Входящие»: прочитано по письму (17.11.2026).
    Route::post('/mail/messages/{message}/seen', [MailController::class, 'seen'])->middleware('park.manage');
    Route::post('/mail/messages/{message}/parse', [MailController::class, 'reparse']);
    Route::post('/mail/messages/{message}/retry', [MailController::class, 'resend']);
    Route::get('/mail/messages/{message}/sent', [MailController::class, 'sent']);
    Route::get('/mail/messages/{message}/state', [MailController::class, 'state']);
    Route::get('/mail/{thread}', [MailController::class, 'show'])->middleware('park.manage');
    Route::get('/mail/{thread}/window', [MailController::class, 'window']);
    Route::get('/mail/{thread}/reply/{message}', [MailController::class, 'reply']);
    Route::post('/mail/{thread}/unread', [MailController::class, 'unread'])->middleware('park.manage');
    Route::post('/mail/{thread}/answered', [MailController::class, 'answered'])->middleware('park.manage');
    Route::post('/mail/{thread}/archive', [MailController::class, 'archive'])->middleware('park.manage');
    Route::post('/mail/case/{kind}/{id}/archive', [MailController::class, 'archiveCase'])->whereIn('kind', ['v', 'c', 't'])->whereNumber('id')->middleware('park.manage');
    Route::post('/mail/{thread}/candidate', [MailController::class, 'candidate']);
    Route::post('/mail/{thread}/link', [MailController::class, 'link']);
    Route::post('/mail/{thread}/vendor', [MailController::class, 'vendor']);
});

// На хосте стоянки ничего, кроме стоянки и входа.
Route::domain(config('xcar.park_host'))->group(function () {
    Route::fallback(fn () => abort(404));
});
