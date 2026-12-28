<?php

namespace App\Providers;

use App\Billing\Acquiring\Gateway;
use App\Billing\Acquiring\YooKassa;
use App\Billing\Events\InvoiceIssued;
use App\Billing\Events\InvoiceRecalled;
use App\Billing\Events\InvoiceShown;
use App\Billing\Events\InvoiceVoided;
use App\Billing\Events\PaymentClaimed;
use App\Billing\Events\PaymentConfirmed;
use App\Billing\Events\PaymentRecorded;
use App\Billing\Events\PaymentRejected;
use App\Billing\Events\PaymentVoided;
use App\Billing\Listeners\AdvanceOnClaim;
use App\Billing\Listeners\AdvanceOnPayment;
use App\Billing\Listeners\CloseLinksWhenSettled;
use App\Billing\Listeners\CreditDealOnManual;
use App\Billing\Listeners\KeepPayLink;
use App\Billing\Listeners\PassTurnOnInvoice;
use App\Billing\Listeners\ReturnOnReject;
use App\Billing\Listeners\StampPaidIn;
use App\Billing\Listeners\StartInvoiceDue;
use App\Billing\Receipts\Listeners\ReceiptForSbp;
use App\Cars\Car;
use App\Cars\Events\CarChanged;
use App\Cars\Jobs\ReadCarDocs;
use App\Chats\Events\ChatMessagePosted;
use App\Chats\Listeners\AttachGuestEnquiry;
use App\Chats\Listeners\MailGuestReply;
use App\Chats\Listeners\ScheduleAutoReply;
use App\Chats\StepAsk;
use App\Garage\Listeners\CloseWhenPaid;
use App\Garage\Listeners\ReopenWhenVoided;
use App\Garage\Listeners\StartPrepOnArrival;
use App\Live\PublishLiveUpdates;
use App\Live\RefreshCar;
use App\Logistics\Actions\MarkPickupLetter;
use App\Logistics\Events\TransportMoved;
use App\Logistics\Listeners\NotifyLogistics;
use App\Logistics\Listeners\RecordHistory;
use App\Logistics\Listeners\RecordOnOffer;
use App\Logistics\Listeners\RefreshLogistics;
use App\Logistics\PickupLetters;
use App\Mail\Actions\ReadSettled;
use App\Mail\Events\MessageFailed;
use App\Mail\Events\MessageSent;
use App\Mail\Extraction\AttachmentReader;
use App\Mail\Extraction\TextAttachmentReader;
use App\Mail\Jobs\ImportThreadFiles;
use App\Mail\OnMessage;
use App\Media\StampOnAdd;
use App\Notifications\CollapseNotices;
use App\Notifications\Notify;
use App\Notifications\RecordDelivery;
use App\Notifications\RetryDelivery;
use App\Offers\Actions\AdvanceOnBuyerData;
use App\Offers\Actions\ConsentByExtraAsk;
use App\Offers\Actions\OwnGarage;
use App\Offers\Debts\Listeners\SettleOnDealChange;
use App\Offers\Events\OfferPublished;
use App\Offers\Events\OfferStateChanged;
use App\Offers\Listeners\ApplySigningWish;
use App\Offers\Listeners\CloseReviews;
use App\Offers\Listeners\ManagerReplied;
use App\Offers\Listeners\FollowParallels;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Offers\Listeners\MarkSupplierLetterWait;
use App\Offers\Listeners\OnInsurerReply;
use App\Offers\Listeners\OpenOriginals;
use App\Offers\Listeners\RetractWhenGone;
use App\Offers\Listeners\SignedOnRelease;
use App\Offers\Listeners\SkipSigningBooking;
use App\Offers\Listeners\SyncHandover;
use App\Offers\Listeners\SyncManagerDone;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\PlannedLetters;
use App\Offers\Share\Jobs\PrepareSharePdf;
use App\Offers\TabIndex;
use App\Offers\TakeApprovals;
use App\Park\Actions\SendPickupLink;
use App\Park\Events\VehicleAccepted;
use App\Park\Events\VehicleCancelled;
use App\Park\Events\VehicleReleased;
use App\Park\Events\VehicleSold;
use App\Park\Listeners\ReleaseSold;
use App\Park\Listeners\ReportDelivery;
use App\Park\Listeners\SyncOffer;
use App\Support\FastDate;
use App\Support\Nav;
use App\Users\Access\EnrollOnLogin;
use App\Users\Auth\WebAuthnProvider;
use App\Users\Listeners\RecordLogin;
use App\Users\Passkeys;
use App\Vendors\Actions\MailClaimDigest;
use App\Workflow\Events\StageEntered;
use ArrayObject;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laragear\WebAuthn\Assertion\Validator\AssertionValidator;
use Livewire\Blaze\Blaze;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Файлы `views/components`, которые рисуют как шаблон — `view()`, `@include`: под Blaze файл — определение функции и
     * рисует пустоту, поэтому они — обычным Blade. Новый такой вызов без строки здесь ловит `scripts/blade-lint.php`.
     */
    public const PLAIN_COMPONENTS = ['ui/detail', 'park/table-row', 'offer/favorite-stream', 'offer/estimate-due', 'ui/share-link-buttons', 'vendor/tariff-step', 'park/report-file', 'billing/card-files'];

    public function register(): void
    {
        // Даты моделей и now() — `FastDate`: переводит «9 окт» без переводчика Carbon на каждый вызов.
        Date::use(FastDate::class);
        $this->app->scoped(FastDate::WORDS, fn () => new ArrayObject);
        $this->app->scoped(StepAsk::HELD, fn () => new ArrayObject);
        // Уведомления из веб-запроса — одним заданием, кому и куда решает воркер (`DeliverNotice`, 12.12.2026). `extend`, а не
        // своя привязка: провайдер уведомлений отложенный и перепривязал бы менеджер каналов после нас.
        $this->app->extend(\Illuminate\Notifications\ChannelManager::class, fn ($manager, $app) => new \App\Notifications\NoticeChannels($app));
        // Сканы и документы из писем пока не читаются; сюда встанет OCR или модель по API.
        $this->app->bind(AttachmentReader::class, TextAttachmentReader::class);
        // Эквайринг — ЮKassa, подключённая в СберБизнесе.
        $this->app->bind(Gateway::class, YooKassa::class);
    }

    public function boot(): void
    {
        // Ссылка рейса исполнителя (`/trip/{code}`, 11 маршрутов) — один бюджет на все её действия, а не по 60 у каждого
        // (`Http\Middleware\Throttle` считает по маршруту, 03.12.2026): страница с фото и загрузки укладываются, перебор — нет.
        RateLimiter::for('trip', fn (Request $request) => Limit::perMinute(240)->by($request->ip()));
        // Своё действие (любой не-GET вошедшего) меняет его же числа навигации — они посчитаются заново (`Nav::touch`):
        // с 18.11.2026 личные числа сайта живут до события, а не полминуты.
        Event::listen(RequestHandled::class, function ($event) {
            if (! $event->request->isMethodSafe() && ($user = $event->request->user())) {
                Nav::touch($user);
            }
            // Раскладка вкладок, тронутая этим запросом и не прочитанная до ответа, — до ответа же (`TabIndex::flush`).
            if (! $event->request->isMethodSafe()) {
                TabIndex::flush();
            }
        });
        // У машины появился документ — её документы читаются сами (`Cars\Jobs\ReadCarDocs`, 07.11.2026).
        Media::created(function ($media) {
            // Файл поставщика (partner.xcar.ru) сам не читается: читается после того, как он отдал цену (`Partner\Handover`).
            if ($media->model_type === Car::class && $media->collection_name === 'papers' && ! $media->getCustomProperty('partner')) {
                ReadCarDocs::dispatch((int) $media->model_id);
            }
        });
        // Локально ленивая загрузка в цикле (N+1) пишется в storage/logs/lazy.log с адресом экрана: видно при проходе
        // экранов, а работа соседних сессий в том же дереве не падает исключением.
        if (! $this->app->isProduction() && ! $this->app->runningUnitTests()) {
            Model::preventLazyLoading();
            Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) {
                Log::build(['driver' => 'single', 'path' => storage_path('logs/lazy.log')])
                    ->info(($this->app->runningInConsole() ? 'console' : request()->method().' '.request()->path()).' '.$model::class.'::'.$relation);
            });
        }
        // Компоненты — функциями (livewire/blaze, 29.10.2026): анонимный компонент Blade стоил 0,1–0,2 мс накладных при
        // копеечном содержимом, а их ~19 на строку таблицы — «Без закупочной» в 667 строк собиралась 4–6 с и падала по 30 с.
        $blaze = Blaze::optimize()->in(resource_path('views/components'));
        foreach (self::PLAIN_COMPONENTS as $plain) {
            $blaze->add(resource_path("views/components/{$plain}.blade.php"), compile: false);
        }
        // Первым: ТС уже выдали — подписание позади, шаги проходятся (28.12.2026, `Offers\ParkHanded`).
        Event::subscribe(SignedOnRelease::class);
        // До `Notify`: «Время подписания», названное заранее, проходит само — «Ваш ход» по нему не уходит.
        Event::subscribe(ApplySigningWish::class);
        // До `Notify`: подписание не в Москве — «Время подписания» и запись проходятся сразу (25.11.2026).
        Event::subscribe(SkipSigningBooking::class);
        // Для менеджера сделка закрыта, когда впереди только наши шаги (25.11.2026, `deals.manager_done_at`).
        Event::subscribe(SyncManagerDone::class);
        Event::subscribe(SettleOnDealChange::class);
        // Шаг «Оригиналы» Совкомбанка — документы, что должны дойти (26.11.2026, `Offers\Originals`).
        Event::subscribe(OpenOriginals::class);
        // «Ждём письмо поставщика», а письмо уже есть — ход наш, «Спросить менеджера» (`SupplierLetterWait`).
        Event::subscribe(MarkSupplierLetterWait::class);
        Event::subscribe(Notify::class);
        Event::subscribe(NotifyLogistics::class);
        Event::subscribe(RecordOnOffer::class);
        Event::listen(TransportMoved::class, RecordHistory::class);
        // Чью машину тронул изменяющий запрос — раскладка вкладок до ответа пересчитывает только её (`TabIndex::patch`, 07.12.2026).
        Event::listen(['eloquent.saved: *', 'eloquent.deleted: *'], fn (string $event, array $models) => TabIndex::touch($models[0] ?? null));
        // Строка выписки привязана или «Не наше», счёт без сделки оплачен — задачи без машины заново после ответа («Разнести
        // поступления», «Оплатить вывоз»): машину это не трогает, и `TabIndex::patch` их не сверит (16.12.2026).
        Event::listen(['eloquent.saved: '.\App\Billing\Bank\Transaction::class, 'eloquent.saved: '.\App\Billing\Invoice::class,
            'eloquent.saved: '.\App\Billing\Payment::class], fn () => \App\Tasks\Sync::looseLater());
        // Файлы письма легли в очередь — в ход машины (`Cars\Progress`), только реально поставленные.
        Event::listen(JobQueued::class, fn (JobQueued $e) => $e->job instanceof ImportThreadFiles && $e->job->announce());
        Event::subscribe(RefreshLogistics::class);
        Event::listen(NotificationSent::class, CollapseNotices::class);
        Event::listen(NotificationSent::class, RecordDelivery::class);
        // Номер попытки задания — каналам уведомлений для журнала («с 2-й попытки», `RetryDelivery`), без запроса на отправку.
        Event::listen(JobProcessing::class, fn ($e) => RetryDelivery::$attempt = $e->job->attempts());
        Event::subscribe(PublishLiveUpdates::class);
        Event::subscribe(OnMessage::class);
        Event::subscribe(SyncOffer::class);
        Event::subscribe(ReportDelivery::class);
        // Письмо «Согласование реализации» ушло — владельцу в Telegram (`MailClaimDigest`, 14.11.2026).
        Event::listen(MessageSent::class, [MailClaimDigest::class, 'sent']);
        Event::subscribe(SyncHandover::class);
        Event::subscribe(OnInsurerReply::class);
        Event::listen(StageEntered::class, [AdvanceOnBuyerData::class, 'entered']);
        // «Беру в работу» уже сказано в доп. просьбе (27.11.2026) — «Согласие менеджера» проходит само.
        Event::listen(StageEntered::class, [ConsentByExtraAsk::class, 'entered']);
        // Гараж «Себе» (13.12.2026): «Согласие менеджера» и «Оплата подбора» без менеджера проходят сами.
        Event::listen(StageEntered::class, [OwnGarage::class, 'entered']);
        // Запланированное письмо поставщику уходит по «Беру в работу», снимается по отказу (27.11.2026, `PlannedLetters`).
        Event::listen(StageEntered::class, [PlannedLetters::class, 'entered']);
        // «Беру в работу» за менеджера ждал согласования, а шаг сменился — просьба не нужна (`Offers\TakeApprovals`, 07.12.2026).
        Event::listen(StageEntered::class, [TakeApprovals::class, 'entered']);
        Event::listen(StageEntered::class, [FollowParallels::class, 'handle']);
        // Шаг сдвинул сотрудник — почта машины до этого прочитана (`ReadSettled`).
        Event::listen(StageEntered::class, [ReadSettled::class, 'onStage']);
        Event::subscribe(CloseReviews::class);
        Event::subscribe(MarkSupplierLetter::class);
        Event::listen(OfferStateChanged::class, RetractWhenGone::class);
        Event::listen(TransportMoved::class, StartPrepOnArrival::class);
        // Письма поставщику о вывозе (23.11.2026, Совкомбанк): назначили день или забрали — админам уведомление о деле письма.
        Event::listen(TransportMoved::class, [PickupLetters::class, 'moved']);
        Event::listen(MessageFailed::class, [MarkPickupLetter::class, 'failed']);
        Event::listen(VehicleSold::class, SendPickupLink::class);
        Event::listen(VehicleAccepted::class, ReleaseSold::class);
        // ТС приняли — заявки на приём прочитаны; выдали или отменили — все письма до этого (`ReadSettled`).
        Event::listen(VehicleAccepted::class, fn (VehicleAccepted $e) => app(ReadSettled::class)->vehicle($e->vehicle, intake: true));
        Event::listen([VehicleReleased::class, VehicleCancelled::class], fn (VehicleReleased|VehicleCancelled $e) => app(ReadSettled::class)->vehicle($e->vehicle));
        Event::listen(PaymentRecorded::class, AdvanceOnPayment::class);
        Event::listen(PaymentRecorded::class, CloseWhenPaid::class);
        Event::listen([PaymentRecorded::class, PaymentVoided::class], StampPaidIn::class);
        Event::listen(\App\Billing\Events\PaidOnline::class, \App\Chats\Listeners\AnswerPaidLink::class);
        Event::listen(PaymentRecorded::class, \App\Chats\Listeners\SendFeeAct::class);
        Event::listen(PaymentClaimed::class, AdvanceOnClaim::class);
        Event::listen(PaymentConfirmed::class, AdvanceOnPayment::class);
        // Оплата строкой выписки СБП-QR без попытки по ссылке — чек кассой Эвотор; отменили — возврат прихода (01.12.2026).
        Event::listen([PaymentConfirmed::class, PaymentVoided::class], ReceiptForSbp::class);
        Event::listen(StageEntered::class, [AdvanceOnPayment::class, 'entered']);
        Event::listen(StageEntered::class, StartInvoiceDue::class);
        Event::listen(PaymentRejected::class, ReturnOnReject::class);
        Event::listen([PaymentRecorded::class, InvoiceVoided::class], CloseLinksWhenSettled::class);
        Event::listen([InvoiceIssued::class, InvoiceShown::class, PaymentRecorded::class, PaymentVoided::class], KeepPayLink::class);
        Event::listen([InvoiceIssued::class, InvoiceShown::class, InvoiceVoided::class, InvoiceRecalled::class, PaymentRecorded::class], PassTurnOnInvoice::class);
        Event::listen([InvoiceVoided::class, PaymentVoided::class], ReopenWhenVoided::class);
        Event::listen([PaymentRecorded::class, PaymentVoided::class, InvoiceVoided::class], CreditDealOnManual::class);
        Event::listen(Login::class, AttachGuestEnquiry::class);
        Event::listen(Login::class, EnrollOnLogin::class);
        Event::listen(Login::class, RecordLogin::class);
        Event::listen(ChatMessagePosted::class, ScheduleAutoReply::class);
        Event::listen(ChatMessagePosted::class, MailGuestReply::class);
        Event::listen(ChatMessagePosted::class, ManagerReplied::class);
        Event::subscribe(Passkeys::class);
        Event::listen(MediaHasBeenAddedEvent::class, StampOnAdd::class);
        // Машина поменялась (поля из любой двери, файлы) — её экраны перечитываются на всех хостах.
        Event::listen(CarChanged::class, RefreshCar::class);
        // PDF шеринга по умолчанию — заранее, для сайта и бота предложений (21.10.2026): вышло в продажу или у открытого
        // сменились кадры.
        Event::listen(OfferPublished::class, fn (OfferPublished $e) => PrepareSharePdf::dispatch($e->offer->id));
        Event::listen(CarChanged::class, function (CarChanged $e) {
            if (in_array('photos', $e->fields, true) && ($id = Offer::where('car_id', $e->carId)->where('state', OfferState::Open)->value('id'))) {
                PrepareSharePdf::dispatch($id);
            }
        });
        Event::listen(MediaHasBeenAddedEvent::class, fn (MediaHasBeenAddedEvent $e) => RefreshCar::media($e->media, added: true));
        Event::listen('eloquent.saved: '.Media::class, fn (Media $m) => RefreshCar::media($m));
        // Шаг маршрута в действии помнится до первой записи позиции и до отката (`Workflow\PositionMemo`, 20.12.2026).
        Event::listen(['eloquent.saved: '.\App\Workflow\Position::class, 'eloquent.deleted: '.\App\Workflow\Position::class],
            fn (\App\Workflow\Position $p) => \App\Workflow\PositionMemo::forget($p->offer_id));
        Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, function () {
            \App\Workflow\PositionMemo::flush();
            // Марки и модели в памяти процесса: заведённая внутри откатанной транзакции не осталась (`Cars\RefCache`).
            \App\Cars\RefCache::flush();
        });
        Event::listen('eloquent.deleted: '.Media::class, fn (Media $m) => RefreshCar::media($m, gone: true));
        Auth::provider('xcar-webauthn', fn (Application $app, array $config) => new WebAuthnProvider(
            $app->make('hash'),
            $config['model'],
            $app->make(AssertionValidator::class),
            $config['password_fallback'] ?? true,
        ));
        Paginator::defaultView('vendor.pagination.xcar');
        // После выкладки Turbo видит новый хэш и делает одну полную загрузку —
        // иначе дописывает второй бандл рядом со старым: два Turbo, два Stimulus.
        Vite::useScriptTagAttributes(['data-turbo-track' => 'reload']);
        Vite::useStyleTagAttributes(['data-turbo-track' => 'reload']);
    }
}
