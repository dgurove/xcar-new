<?php

use App\Http\Admin\CleanPhotoController;
use App\Http\Admin\UserController;
use App\Http\Cabinet\BuyerController;
use App\Http\Cabinet\BuyerInterestController;
use App\Http\Cabinet\ChatController as CabinetChatController;
use App\Http\Cabinet\ContractDataController;
use App\Http\Cabinet\DealContractController;
use App\Http\Cabinet\DealController;
use App\Http\Cabinet\GroupController;
use App\Http\Cabinet\InviteController;
use App\Http\Cabinet\ListsController;
use App\Http\Cabinet\MoneyController;
use App\Http\Cabinet\NotificationController;
use App\Http\Cabinet\PartyCardController;
use App\Http\Cabinet\PassportScanController;
use App\Http\Cabinet\ProfileController;
use App\Http\Cabinet\RegionController;
use App\Http\Cabinet\ShowingController;
use App\Http\FeeContractController;
use App\Http\Garage\CarController as GarageCarController;
use App\Http\Garage\PickupController as GaragePickupController;
use App\Http\Garage\SettlementController as GarageSettlementController;
use App\Http\Live\FragmentController;
use App\Http\Live\UnhandledController;
use App\Http\Live\PerfController;
use App\Http\Live\VisitedController;
use App\Http\PeopleController;
use App\Http\PeopleMailController;
use App\Http\Pwa\PushController;
use App\Http\Pwa\PwaController;
use App\Http\SearchController;
use App\Http\SearchRecentController;
use App\Http\Site\ArchiveController;
use App\Http\Site\BidController;
use App\Http\Site\CatalogController;
use App\Http\Site\ChatController;
use App\Http\Site\EnquiryController;
use App\Http\Site\EstimateController;
use App\Http\Site\FavoriteController;
use App\Http\Site\FileController;
use App\Http\Site\InterestController;
use App\Http\Site\JpegController;
use App\Http\Site\LandingController;
use App\Http\Site\NoteController;
use App\Http\Site\OfferController;
use App\Http\Site\PayController;
use App\Http\Site\PickupController;
use App\Http\Site\PurchaseController;
use App\Http\Site\ShareController;
use App\Support\LegacyAdmin;
use App\Users\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/manifest.webmanifest', [PwaController::class, 'manifest']);
Route::get('/offline', [PwaController::class, 'offline']);
// Ручная проверка связи (22.12.2026): один запрос, залп к Яндексу, залп к нам. По ссылке, в меню её нет.
Route::view('/net-check', 'site.net-check')->middleware('auth');
Route::get('/offline/files', [PwaController::class, 'files']);
Route::post('/offline/loop', [PwaController::class, 'loop'])->middleware('throttle:6,1');
Route::get('/sw.js', [PwaController::class, 'worker']);
Route::get('/icons.svg', [PwaController::class, 'icons']);
// «Не присылать на почту» из письма: подписанная ссылка, без входа.
Route::match(['get', 'post'], '/mail/unsubscribe/{user}', [NotificationController::class, 'unsubscribe'])->middleware('signed')->name('mail.unsubscribe');
// Подтверждение почты из письма — без входа, подписанной ссылкой на 3 дня (`SecurityLetter::verify`).
Route::get('/mail/verify/{user}/{hash}', [NotificationController::class, 'verifyMail'])->middleware('signed')->name('mail.verify');
Route::post('/push/subscription', [PushController::class, 'store'])->middleware('auth');
Route::delete('/push/subscription', [PushController::class, 'destroy'])->middleware('auth');
Route::post('/push/test', [PushController::class, 'test'])->middleware(['auth', 'throttle:6,1']);
Route::post('/push/confirm', [PushController::class, 'confirm'])->middleware('auth');
Route::post('/push/state', [PushController::class, 'state'])->middleware(['auth', 'throttle:20,1']);

// Без стены: обращение (и гостю по cookie), юридические страницы.
Route::get('/contacts', [EnquiryController::class, 'show']);
Route::post('/contacts', [EnquiryController::class, 'store'])->middleware('throttle:5,1');
Route::get('/contacts/open/{chat}', [EnquiryController::class, 'open'])->middleware('signed')->name('contacts.open');
Route::view('/privacy', 'site.pages.obrabotka-dannyh');
Route::view('/terms', 'site.pages.soglashenie');
Route::view('/company', 'site.pages.o-kompanii');
Route::view('/consent', 'site.pages.soglasie');
// Анкеты и QR стоянки: анкета покупателя (получение) и собственника (сдача) по ссылке от страховой и страница, которую
// открывает камера по QR пропуска. Вид — `kind` в `defaults`.
foreach (['pickup' => 'release', 'dropoff' => 'intake'] as $path => $kind) {
    Route::get("/{$path}/{code}", [PickupController::class, 'show'])->where('code', '[0-9A-Za-z]{20}')->defaults('kind', $kind)->middleware('throttle:60,1');
    Route::post("/{$path}/{code}", [PickupController::class, 'store'])->where('code', '[0-9A-Za-z]{20}')->defaults('kind', $kind)->middleware('throttle:5,1');
    Route::post("/{$path}/{code}/resend", [PickupController::class, 'resend'])->where('code', '[0-9A-Za-z]{20}')->defaults('kind', $kind)->middleware('throttle:3,10');
}
// В QR адрес заглавными (буквенно-цифровой режим, крупные модули) — путь /P/…, руками набирают /p/….
Route::get('/pass/{code}', [PickupController::class, 'dealPass'])->where('code', '[0-9A-Za-z]{20}')->middleware('throttle:60,1');
Route::get('/p/{code}', [PickupController::class, 'scanned'])->where('code', '[0-9A-Za-z]{20}')->middleware('throttle:60,1');
Route::get('/P/{code}', [PickupController::class, 'scanned'])->where('code', '[0-9A-Za-z]{20}')->middleware('throttle:60,1');
// Оплата по ссылке: страница плательщика без входа и уведомления ЮKassa (без CSRF — `hooks/*` в исключениях).
Route::get('/pay/{code}', [PayController::class, 'show'])->where('code', '[2-9a-z]{12}')->middleware('throttle:60,1');
Route::post('/pay/{code}', [PayController::class, 'go'])->where('code', '[2-9a-z]{12}')->middleware('throttle:10,1');
Route::get('/pay/{code}/status', [PayController::class, 'status'])->where('code', '[2-9a-z]{12}')->middleware('throttle:60,1');
Route::get('/pay/banks/{schema}.png', [PayController::class, 'bankLogo'])->where('schema', 'bank\d{12}')->middleware('throttle:300,1');
Route::post('/hooks/yookassa', [PayController::class, 'hook'])->middleware('throttle:120,1');
Route::post('/hooks/sber-qr', [PayController::class, 'sberHook'])->middleware('throttle:120,1');
// Шлюз Сбера по документации шлёт POST JSON; прежние версии его шлюза слали GET с параметрами — принимаем оба: обработчик
// только перечитывает статус заказа.
Route::match(['get', 'post'], '/hooks/sber-ecom', [PayController::class, 'sberHook'])->middleware('throttle:120,1');
// Лента чата открыта и гостю с обращением — право решает Chat::allows по cookie.
Route::get('/chats/{chat}/messages', [ChatController::class, 'messages'])->middleware('throttle:120,1');
Route::post('/chats/{chat}/messages', [ChatController::class, 'post'])->middleware('throttle:30,1');
Route::get('/chats/{chat}/messages/{seq}', [ChatController::class, 'message'])->whereNumber('seq');
Route::patch('/chats/{chat}/messages/{seq}', [ChatController::class, 'edit'])->whereNumber('seq')->middleware('throttle:30,1');
Route::delete('/chats/{chat}/messages/{seq}', [ChatController::class, 'destroy'])->whereNumber('seq')->middleware('throttle:30,1');
Route::post('/chats/{chat}/typing', [ChatController::class, 'typing'])->middleware('throttle:30,1');
Route::get('/chats/{chat}/files/{file}', [ChatController::class, 'file']);
// «Это паспорт / договор / …» — файл чата сделки в сделку (10.12.2026, `Chats\Actions\FileToDeal`).
Route::post('/chats/{chat}/files/{file}/deal', [ChatController::class, 'toDeal'])->middleware(['auth', 'throttle:30,1']);
// То же сообщением при отправке (окно «Это паспорт / договор…», 12.12.2026): вторым запросом после самого сообщения.
Route::post('/chats/{chat}/messages/{seq}/deal', [ChatController::class, 'messageToDeal'])->whereNumber('seq')->middleware(['auth', 'throttle:30,1']);
// Паспорт ли выбранные фото — пока менеджер жмёт «Вы уверены?» (15.12.2026, `Chats\Actions\SniffPassport`).
Route::post('/chats/{chat}/sniff', [ChatController::class, 'sniff'])->middleware(['auth', 'throttle:20,1']);

// Первый экран для гостя; вошедшего и установленное приложение уводит в предложения.
Route::get('/', [LandingController::class, 'site']);

// Сайт закрыт: дальше только с открытым доступом (SiteWall).
Route::middleware('wall')->group(function () {
    Route::get('/offers', [CatalogController::class, 'index'])->name('home');
    Route::get('/search', SearchController::class);
    // История поиска (18.12.2026, `Search\Recent`): запомнить по ходу работы, смахнуть строку, «Очистить».
    Route::post('/search/recents', [SearchRecentController::class, 'store'])->middleware('throttle:120,1');
    Route::delete('/search/recents', [SearchRecentController::class, 'clear']);
    Route::delete('/search/recents/{recent}', [SearchRecentController::class, 'destroy']);
    Route::view('/faq', 'site.pages.voprosy');
    Route::get('/gallery', [CatalogController::class, 'gallery']);
    Route::get('/offers/cards', [FragmentController::class, 'cards']);
    // Архив менеджера (23.11.2026) — раньше `/offers/{offer}`: иначе «archive» искался бы номером.
    Route::get('/offers/archive', [ArchiveController::class, 'index'])->middleware('ability:seesOfferArchive');
    Route::get('/offers/{offer}', [OfferController::class, 'show'])->name('offers.show');
    Route::get('/offers/{offer}/card', [FragmentController::class, 'card']);
});

Route::middleware(['auth', 'wall'])->group(function () {
    // Подбором суммы по «недостаточна для снятия резерва» не вычислить порог (13.10.2026): не чаще 6 раз в минуту.
    Route::post('/offers/{offer}/confirm', [BidController::class, 'store'])->middleware('throttle:6,1');
    Route::post('/offers/{offer}/confirm/check', [BidController::class, 'check'])->middleware('throttle:20,1');
    // «Просмотрено» на карточках — маячок при открытии с карточки или строки (`ReadOffer`).
    Route::post('/offers/{offer}/read', [OfferController::class, 'read']);
    // Оценка цены продажи черновика, отданного менеджеру на оценку (11.10.2026).
    Route::post('/offers/{offer}/estimate', [EstimateController::class, 'store'])->middleware('ability:isManager');
    Route::post('/offers/{offer}/estimate/decline', [EstimateController::class, 'decline'])->middleware('ability:isManager');
    // Админ подтверждает за менеджера — выбор в шторке «За какого менеджера?».
    Route::post('/confirmations/{bid}/withdraw', [BidController::class, 'withdraw']);
    // Своё подтверждение, пока ждёт решения (22.11.2026): цена и вид «Для покупателя» ↔ «В гараж» (`ReviseBid`).
    Route::post('/confirmations/{bid}/revise', [BidController::class, 'revise']);
    Route::post('/confirmations/{bid}/counter/answer', [BidController::class, 'answerCounter']);
    Route::post('/confirmations/{bid}/counter/remind', [BidController::class, 'remindCounter']);
    // Выросла закупочная — ответ менеджера (28.10.2026, `AnswerReprice`).
    Route::post('/reprice-asks/{ask}', [BidController::class, 'answerReprice']);
    // Новая цена в идущей сделке — ответ менеджера из чата (28.12.2026, `PriceTalk`); путь `deals` общий с XCAR Chat.
    Route::post('/deals/{deal}/price-talk', [\App\Http\Cabinet\PriceTalkController::class, 'store'])->whereNumber('deal');
    Route::post('/offers/{offer}/interest', [InterestController::class, 'store'])->middleware('throttle:30,1');
    Route::delete('/offers/{offer}/interest', [InterestController::class, 'destroy']);
    Route::post('/offers/{offer}/favorites', [FavoriteController::class, 'toggle']);
    // Личная заметка к ТС (18.10.2026): сохраняется сама при наборе и при уходе со страницы (sendBeacon — только POST).
    Route::post('/offers/{offer}/note', [NoteController::class, 'update'])->middleware('throttle:60,1');
    Route::match(['get', 'post'], '/offers/{offer}/pdf', [ShareController::class, 'pdf']);
    Route::get('/offers/{offer}/share-photos', [ShareController::class, 'photos']);
    Route::get('/offers/{offer}/photo/{media}', [ShareController::class, 'photo'])->whereNumber('media');
    Route::post('/offers/{offer}/photos/warm', [ShareController::class, 'warm'])->middleware('throttle:240,1');
    Route::post('/offers/{offer}/zip', [ShareController::class, 'zip']);
    Route::post('/share/error', [ShareController::class, 'report'])->middleware('throttle:30,1');
    Route::get('/offers/{offer}/chat', [OfferController::class, 'chat']);
    Route::post('/offers/{offer}/chat', [ChatController::class, 'open']);
    Route::post('/chats/support', [ChatController::class, 'support'])->middleware(['ability:usesSite', 'throttle:30,1']);
    // Первое сообщение лички (22.11.2026, `Chats\Direct`): сайт, CRM и XCAR Chat — один путь, личка заводится здесь же.
    Route::post('/chats/with/{user}', [ChatController::class, 'direct'])->whereNumber('user')->middleware('throttle:30,1');

    Route::get('/account', [ProfileController::class, 'profile'])->name('cabinet');
    Route::put('/account', [ProfileController::class, 'update']);
    Route::permanentRedirect('/account/profile', '/account');
    // Сайтовое — не тем, у кого только парковка (управляющий в кабинете видит профиль и уведомления).
    Route::middleware('ability:usesSite')->group(function () {
        Route::get('/account/favorites', [ListsController::class, 'favorites']);
        // Чаты — раздел таб-бара (18.11.2026; прежде `/account/chats` и пилюлей `/deals/chats` — оба 301, `Paths::MOVED`).
        // Экран чата — только цифрами: `/chats/{id}/messages|files|typing` выше — лента, она открыта и гостю.
        Route::get('/chats', [CabinetChatController::class, 'index']);
        Route::get('/chats/rows', [CabinetChatController::class, 'rows']);
        Route::get('/chats/offer/{offer}', [CabinetChatController::class, 'offer']);
        Route::get('/chats/support', [CabinetChatController::class, 'support']);
        Route::get('/chats/with/{user?}', [CabinetChatController::class, 'with'])->whereNumber('user');
        Route::get('/chats/{chat}', [CabinetChatController::class, 'show'])->whereNumber('chat');
        Route::get('/account/interests', [ListsController::class, 'interests']);
        // Данные для договора у самого покупателя (19.10.2026).
        Route::get('/account/contract', [ContractDataController::class, 'show']);
        Route::put('/account/contract', [ContractDataController::class, 'update']);
        // Скан паспорта покупателя (11.10.2026): загрузка страницы и опрос распознанного.
        Route::post('/parties/{party}/passport/{page}', [PassportScanController::class, 'upload'])->whereIn('page', ['main', 'reg'])->middleware('throttle:30,1');
        Route::get('/parties/{party}/passport/live', [PassportScanController::class, 'live']);
        Route::post('/parties/{party}/passport/read', [PassportScanController::class, 'read'])->middleware('throttle:10,1');
        Route::post('/parties/{party}/passport/{page}/rotate', [PassportScanController::class, 'rotate'])->whereIn('page', ['main', 'reg'])->middleware('throttle:30,1');
        Route::get('/parties/{party}/passport.pdf', [PassportScanController::class, 'pdf']);
        // Карточка организации файлами (27.11.2026): у ИП и организации — вместо полей, внесём мы.
        Route::post('/parties/{party}/card', [PartyCardController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/parties/{party}/card/{media}', [PartyCardController::class, 'destroy'])->whereNumber('media');
        Route::get('/parties/{party}/card/live', [PartyCardController::class, 'live']);
        Route::post('/parties/{party}/card/read', [PartyCardController::class, 'reread'])->middleware('throttle:10,1');
        Route::post('/parties/{party}/card/{media}/rotate', [PartyCardController::class, 'rotate'])->whereNumber('media')->middleware('throttle:30,1');
    });

    Route::get('/account/invoices/{invoice}/pdf', [MoneyController::class, 'pdf']);
    Route::get('/account/invoices/{invoice}/fee-act', [FeeContractController::class, 'act']);
    // Документы и файлы с закрытого диска — на любом хосте.
    Route::get('/files/{media}', [FileController::class, 'show']);
    // Кадр без водяного знака — сотруднику и менеджеру, что уже ответил по машине (`Media\CleanFor`, `MediaUrl`), на любом хосте.
    Route::get('/clean/{media}/{size?}', [CleanPhotoController::class, 'show'])->whereNumber('media')->whereIn('size', ['320', '640', '960', 'jpg']);
    // Кадр медиатеки JPEG-ом для «Скачать» в просмотре фото (`/media`, `/hot` — webp с диска мимо PHP).
    Route::get('/jpg/{path}', [JpegController::class, 'show'])->where('path', '(media|hot)/.+\.webp');

    Route::get('/account/notifications', [NotificationController::class, 'index']);
    Route::get('/account/notifications/latest', [NotificationController::class, 'latest']);
    Route::post('/account/notifications/read', [NotificationController::class, 'readAll']);
    Route::post('/account/notifications/{id}/read', [NotificationController::class, 'toggleRead']);
    Route::post('/account/notifications/{id}/opened', [NotificationController::class, 'seen']);
    Route::get('/account/regions', [RegionController::class, 'show']);
    Route::put('/account/regions', [RegionController::class, 'update']);
    Route::get('/account/notifications/settings', [NotificationController::class, 'settingsPage']);
    Route::put('/account/notifications/settings', [NotificationController::class, 'settings']);
    Route::post('/account/notifications/verify-mail', [NotificationController::class, 'sendVerify']);
    Route::post('/account/notifications/check', [NotificationController::class, 'test'])->middleware('throttle:3,1');
    Route::get('/account/notifications/{id}', [NotificationController::class, 'open']);

    Route::get('/live/badges', [FragmentController::class, 'badges']);
    // Неразобранные письма владельцу (30.12.2026, `Mail\Unhandled`) — окном на любом хосте и страницей.
    Route::get('/letters', [UnhandledController::class, 'page']);
    Route::prefix('/live/letters')->group(function () {
        Route::get('/', [UnhandledController::class, 'index']);
        Route::get('/cars', [UnhandledController::class, 'cars']);
        Route::get('/attachments/{attachment}', [UnhandledController::class, 'attachment']);
        Route::post('/{thread}/link', [UnhandledController::class, 'link'])->whereNumber('thread');
        Route::post('/{thread}/unlink', [UnhandledController::class, 'unlink'])->whereNumber('thread');
        Route::post('/{kind}/{id}/settle', [UnhandledController::class, 'settle'])->whereIn('kind', ['letter', 'chain', 'foreign', 'stuck', 'spam'])->whereNumber('id');
    });
    // Замеры нажатий с телефонов (`lib/perf.js`) — в журнал `perf-*.log`.
    Route::post('/live/perf', [PerfController::class, 'store'])->middleware('throttle:240,1');
    // Заранее загруженную страницу открыли — отметки обычного захода (`VisitedController`).
    Route::post('/live/visited', VisitedController::class)->middleware('throttle:240,1');
    // Пункты меню значка связи — по открытию меню (`x-ui.links`), а не 3–4 запроса на каждую строку списка.
    Route::get('/live/car-links/{kind}/{id}', [FragmentController::class, 'carLinks'])->whereIn('kind', ['o', 'v', 't'])->whereNumber('id')->middleware('ability:isAdmin');

    // Приглашения — менеджеру и админу один экран (чужому 404 в контроллере); прежний адрес — навсегда сюда.
    Route::get('/account/invites', [InviteController::class, 'index']);
    Route::post('/account/invites', [InviteController::class, 'store']);
    Route::post('/account/invites/{invite}/off', [InviteController::class, 'disable']);
    Route::post('/account/invites/{invite}/mail', [InviteController::class, 'mail']);
    Route::post('/account/invites/{invite}/on', [InviteController::class, 'enable']);

    // Сделки — раздел таб-бара менеджеру и админу (админу все, ведёт он их в CRM; чужому 404 в контроллере).
    Route::get('/deals', [DealController::class, 'index']);
    Route::get('/deals/{deal}', [DealController::class, 'show']);

    // Пользователи — админу тот же экран, что в CRM (чужому 404 в контроллере).
    Route::get('/account/users', [UserController::class, 'index']);
    Route::get('/account/users/{user}', [UserController::class, 'show'])->whereNumber('user');
    Route::put('/account/users/{user}', [UserController::class, 'update']);
    Route::delete('/account/users/{user}', [UserController::class, 'destroy']);
    Route::post('/account/users/{user}/access', [UserController::class, 'decide']);
    Route::post('/account/users/{user}/buyer', [UserController::class, 'toBuyer']);
    Route::post('/account/users/{user}/manager', [UserController::class, 'toManager']);
    Route::post('/account/users/{user}/password', [UserController::class, 'passwordLink']);
    Route::post('/account/users/{user}/impersonate', [UserController::class, 'impersonate']);
    Route::put('/account/users/{user}/party', [UserController::class, 'party']);
    Route::get('/account/users/{user}/statement', [UserController::class, 'statement']);
    Route::get('/account/users/{user}/export', [UserController::class, 'export']);

    // Свои сделки и деньги по ним — менеджеру и супер-покупателю (`User::hasDeals`).
    Route::middleware('ability:hasDeals')->group(function () {
        // Деньги менеджера: счета к оплате, вознаграждение, история, реквизиты, акт сверки, выгрузка.
        Route::get('/account/money', [MoneyController::class, 'index']);
        Route::get('/account/money/details', [MoneyController::class, 'details']);
        Route::put('/account/money/details', [MoneyController::class, 'saveDetails']);
        Route::get('/account/money/statement', [MoneyController::class, 'statement']);
        Route::get('/account/money/export', [MoneyController::class, 'export']);
        Route::get('/account/money/invoices/{invoice}', [MoneyController::class, 'invoice']);
        Route::post('/account/money/deals/{deal}/pay', [MoneyController::class, 'pay'])->middleware('own:deal');
        Route::post('/account/money/deals/{deal}/pay/doc', [MoneyController::class, 'payDoc'])->middleware('own:deal');
        Route::post('/account/money/invoices/{invoice}/links', [MoneyController::class, 'link']);
        Route::delete('/account/money/links/{link}', [MoneyController::class, 'cancelLink']);
        Route::put('/account/money/links/{link}/email', [MoneyController::class, 'linkEmail']);
        Route::get('/account/money/invoices/{invoice}/payments/{payment}/slip', [MoneyController::class, 'slip']);
        Route::get('/account/money/deals/{deal}', [MoneyController::class, 'deal'])->middleware('own:deal');

        // Действия по сделке.
        Route::middleware('own:deal')->group(function () {
            Route::get('/deals/{deal}/chat', [DealController::class, 'chat']);
            Route::post('/deals/{deal}/reply', [DealController::class, 'answer']);
            // Доп. просьба поставщику (18.11.2026, `Offers\ExtraAsk`): «Беру в работу» / «Я передумал» после ответа поставщика.
            Route::post('/deals/{deal}/extra-ask', [DealController::class, 'extraAsk']);
            // «Доп. запрос…» рядом с «Беру в работу» (27.11.2026, `Offers\ExtraWant`): менеджер отмечает, что запросить у поставщика.
            Route::post('/deals/{deal}/extra-want', [DealController::class, 'extraWant']);
            Route::post('/deals/{deal}/signing', [DealController::class, 'signing']);
            Route::post('/deals/{deal}/signing-wish', [DealController::class, 'signingWish']);
            // Время поставщика покупателю не подходит (01.12.2026, `DeclineSigningSlots`).
            Route::post('/deals/{deal}/signing-decline', [DealController::class, 'signingDecline']);
            // Город подписания (25.11.2026, `SetSigningCity`) и поиск города в его шторке.
            Route::post('/deals/{deal}/signing-city', [DealController::class, 'signingCity']);
            Route::get('/deals/{deal}/signing-city/places', [DealController::class, 'signingPlaces']);
            Route::get('/deals/{deal}/signing.ics', [DealController::class, 'signingIcs']);
            Route::put('/deals/{deal}/receiver', [DealController::class, 'receiver']);
            Route::post('/deals/{deal}/pickup', [DealController::class, 'requestPickup']);
            Route::post('/deals/{deal}/picked', [DealController::class, 'picked']);
            Route::put('/deals/{deal}/contract', [DealContractController::class, 'update']);
            Route::put('/deals/{deal}/payer', [DealContractController::class, 'payer']);
            // Подбор счётом-договором на ИП или организацию (27.12.2026, `IssueFeeContract`).
            Route::post('/deals/{deal}/invoices/{invoice}/fee-contract', [FeeContractController::class, 'issue'])->middleware('throttle:20,1');
            Route::get('/deals/{deal}/dkp', [DealContractController::class, 'show']);
            Route::get('/deals/{deal}/dkp.pdf', [DealContractController::class, 'show']);
            Route::get('/deals/{deal}/dkp.docx', [DealContractController::class, 'show']);
            Route::post('/deals/{deal}/files', [DealController::class, 'upload']);
            // «Приложить» одним документом (24.11.2026, `x-ui.photo-pdf`): шаг сделки и подписанный договор.
            Route::post('/deals/{deal}/files/doc', [DealController::class, 'uploadDoc']);
            Route::post('/deals/{deal}/signed/doc', [DealController::class, 'signedDoc']);
            // Ещё документ об оплате после пройденного шага оплаты (18.12.2026, `AddPaymentProof`).
            Route::post('/deals/{deal}/pay-proof/doc', [DealController::class, 'payProofDoc']);
            Route::post('/deals/{deal}/receipt', [DealController::class, 'receipt']);
            Route::post('/deals/{deal}/chat-files', [DealController::class, 'chatFiles']);
            Route::post('/deals/{deal}/buyer-new', [DealController::class, 'buyerNew']);
            Route::post('/deals/{deal}/later', [DealController::class, 'later']);
            Route::post('/deals/{deal}/remind', [DealController::class, 'remind']);
            Route::delete('/deals/{deal}/files/{media}', [DealController::class, 'removeFile']);
            Route::post('/deals/{deal}/signed', [DealController::class, 'signed']);
            Route::delete('/deals/{deal}/signed/{media}', [DealController::class, 'removeSigned']);
            Route::get('/deals/{deal}/signed-contract.pdf', [DealController::class, 'signedPdf']);
        });
    });

    // Свои покупатели — менеджеру и держателю гаража (`User::keepsBuyers`, 26.11.2026: Ананьев не мог завести клиента в сделку):
    // список, карточка с паспортом, «+ Новый покупатель». Остальное «Покупателей» (приглашения, группы, показы, интерес, доступ) —
    // только менеджеру, ниже.
    Route::middleware('ability:keepsBuyers')->group(function () {
        Route::get('/buyers', [BuyerController::class, 'index']);
        // Тот же список — пунктом кабинета (12.10.2026, владелец: «чтобы точно нашли»).
        Route::get('/account/buyers', [BuyerController::class, 'index']);
        // «+ Новый покупатель» в шторке выбора — на месте, без ухода со страницы (18.10.2026); кого и как — `PeopleController::allows`.
        Route::post('/people', [PeopleController::class, 'store']);
        Route::middleware('own:buyer')->group(function () {
            Route::get('/buyers/{user}', [BuyerController::class, 'show'])->whereNumber('user');
            Route::put('/buyers/{user}/passport', [BuyerController::class, 'passport'])->whereNumber('user');
        });
    });

    // Покупатели менеджера — вторая пилюля «Сделок» (интерес, группы, показы внутри).
    Route::middleware('ability:isManager')->group(function () {
        // Приглашения менеджера — внутри «Покупателей» (тот же экран, что в кабинете у админа).
        Route::get('/buyers/invites', [InviteController::class, 'index']);
        Route::post('/buyers/invites', [InviteController::class, 'store']);
        Route::post('/people/credentials-mail/{token}', [PeopleMailController::class, 'credentials']);
        Route::post('/people/{user}/password-link-mail', [PeopleMailController::class, 'passwordLink']);
        Route::post('/buyers/invites/{invite}/off', [InviteController::class, 'disable']);
        Route::post('/buyers/invites/{invite}/mail', [InviteController::class, 'mail']);
        Route::post('/buyers/invites/{invite}/on', [InviteController::class, 'enable']);
        Route::get('/buyers/interest', [BuyerInterestController::class, 'index']);
        Route::post('/buyers/interest/{interest}', [BuyerInterestController::class, 'update']);
        Route::post('/buyers/groups', [GroupController::class, 'store']);
        Route::middleware('own:group')->group(function () {
            Route::get('/buyers/groups/{group}', [GroupController::class, 'show']);
            Route::put('/buyers/groups/{group}', [GroupController::class, 'update']);
            Route::put('/buyers/groups/{group}/members', [GroupController::class, 'members']);
            Route::delete('/buyers/groups/{group}', [GroupController::class, 'destroy']);
        });
        Route::get('/buyers/showings/new', [ShowingController::class, 'create']);
        Route::get('/buyers/showings/pick', [ShowingController::class, 'pick']);
        Route::post('/buyers/showings', [ShowingController::class, 'store']);
        Route::delete('/buyers/showings', [ShowingController::class, 'destroy']);
        Route::middleware('own:buyer')->group(function () {
            Route::put('/buyers/{user}/groups', [BuyerController::class, 'groups'])->whereNumber('user');
            Route::put('/buyers/{user}/sees', [BuyerController::class, 'sees'])->whereNumber('user');
            Route::post('/buyers/{user}/password', [BuyerController::class, 'passwordLink'])->whereNumber('user');
            Route::post('/buyers/{user}/access', [BuyerController::class, 'access'])->whereNumber('user');
            Route::delete('/buyers/{user}/access', [BuyerController::class, 'closeAccess'])->whereNumber('user');
        });
    });

    // Гараж — машины, выведенные из продажи менеджеру на ремонт (до 30.09.2026 — хост garage.xcar.ru).
    // Внутрь — сотрудники и менеджеры (`ability:canGarage`), свои машины менеджеру — контроллер.
    Route::prefix('garage')->middleware('ability:canGarage')->group(function () {
        Route::get('/', [GarageCarController::class, 'index']);
        Route::get('/cars/{offer}', [GarageCarController::class, 'show']);
        Route::post('/cars/{offer}/costs', [GarageCarController::class, 'storeCost']);
        Route::delete('/cars/{offer}', [GarageCarController::class, 'destroy']);
        // Забирает сам (17.10.2026): «Забрал» здесь, логистов — «Нужен вывоз».
        Route::post('/cars/{offer}/picked', [GarageCarController::class, 'picked']);
        Route::post('/cars/{offer}/pickup', [GarageCarController::class, 'requestPickup']);
        Route::post('/cars/{offer}/waiting', [GarageCarController::class, 'notArrived']);
        Route::put('/costs/{cost}', [GarageCarController::class, 'updateCost']);
        Route::delete('/costs/{cost}', [GarageCarController::class, 'destroyCost']);
        // Этапы: «Готова» — кнопкой; «Продаю» — менеджер ценой, итог и счёт — мы, об оплате сообщает он.
        Route::post('/cars/{offer}/stage', [GarageSettlementController::class, 'stage']);
        Route::post('/cars/{offer}/sold', [GarageSettlementController::class, 'sold']);
        Route::post('/cars/{offer}/price-check', [GarageSettlementController::class, 'priceCheck'])->middleware('throttle:60,1');
        Route::delete('/cars/{offer}/sold', [GarageSettlementController::class, 'unsold']);
        Route::put('/cars/{offer}/buyer-price', [GarageSettlementController::class, 'buyerPrice']);
        Route::put('/cars/{offer}/sale-price', [GarageSettlementController::class, 'salePrice']);
        Route::post('/cars/{offer}/settle', [GarageSettlementController::class, 'settle']);
        Route::post('/cars/{offer}/payments', [GarageSettlementController::class, 'pay']);
        Route::post('/cars/{offer}/checkout', [GarageSettlementController::class, 'checkout']);
        Route::post('/cars/{offer}/links', [GarageSettlementController::class, 'link']);
        Route::delete('/cars/{offer}/links/{link}', [GarageSettlementController::class, 'cancelLink']);
        Route::get('/cars/{offer}/invoice/pdf', [GarageSettlementController::class, 'pdf']);
        Route::delete('/cars/{offer}/invoice', [GarageSettlementController::class, 'voidInvoice']);
        // Вывоз, порученный менеджеру (04.10.2026): страница ТС и «Забрал».
        Route::get('/pickups/{offer}', [GaragePickupController::class, 'show']);
    });

    Route::get('/purchases', [PurchaseController::class, 'index'])->middleware('ability:canSeePurchases');
    Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->middleware('ability:canSeePurchases');
    Route::get('/purchases/{purchase}/{car}', [PurchaseController::class, 'car'])->middleware('ability:canSeePurchases');
    Route::match(['get', 'post'], '/purchases/{purchase}/{car}/pdf', [ShareController::class, 'carPdf'])->middleware('ability:canSeePurchases');
    Route::get('/purchases/{purchase}/{car}/share-photos', [ShareController::class, 'carPhotos'])->middleware('ability:canSeePurchases');
    Route::get('/purchases/{purchase}/{car}/photo/{media}', [ShareController::class, 'carPhoto'])->whereNumber('media')->middleware('ability:canSeePurchases');
    Route::post('/purchases/{purchase}/{car}/photos/warm', [ShareController::class, 'carWarm'])->middleware(['ability:canSeePurchases', 'throttle:240,1']);
    Route::post('/purchases/{purchase}/{car}/zip', [ShareController::class, 'carZip'])->middleware('ability:canSeePurchases');
    Route::post('/purchases/{purchase}/{car}/price', [PurchaseController::class, 'offer'])->middleware('ability:canSeePurchases');
    Route::post('/purchases/prices/{offer}/withdraw', [PurchaseController::class, 'withdraw'])->middleware('ability:canSeePurchases');
    Route::post('/purchases/{purchase}/intro', [PurchaseController::class, 'intro'])->middleware('ability:canSeePurchases');
});

// Прежняя админка: по привычке идут на xcar.ru/admin/… — уводим в CRM.
Route::get('/admin/{path?}', fn (string $path = '') => redirect(LegacyAdmin::target($path, request()->getQueryString()), 301))->where('path', '.*');

if (app()->isLocal()) {
    // Вход без пароля для проверки глазами: /dev/login/1 — первый пользователь.
    Route::get('/dev/login/{user}', function (int $user) {
        auth()->login(User::withoutGlobalScope('demo')->findOrFail($user), true);

        return redirect('/');
    });

    // На сервере медиатеку раздаёт Caddy; artisan serve этого не умеет.
    foreach (['media', 'hot'] as $disk) {
        Route::get("/{$disk}/{path}", function (string $path) use ($disk) {
            $file = Storage::disk($disk)->path($path);
            abort_unless(is_file($file), 404);

            return response()->file($file, ['Cache-Control' => 'public, max-age=3600']);
        })->where('path', '.*');
    }
}

// Неизвестный адрес сайта — 404 через маршрут, как у CRM и парковки: с сессией, вошедший видит свою оболочку, а не гостевую.
Route::fallback(fn () => abort(404));
