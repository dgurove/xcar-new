<?php

use App\Billing\Acquiring\Console\BackfillPayLinks;
use App\Billing\Acquiring\Console\SyncAcquiring;
use App\Billing\Bank\Console\BuyersFromStatementCommand;
use App\Billing\Bank\Console\HistoryCommand;
use App\Billing\Bank\Console\LinkCommand;
use App\Billing\Bank\Console\MatchByVinCommand;
use App\Billing\Bank\Console\PerpetualSecret;
use App\Billing\Bank\Console\SyncBank;
use App\Billing\Bank\Console\WatchSbp;
use App\Billing\Console\CloseMonthCommand;
use App\Billing\Console\ClosePaidClaims;
use App\Billing\Console\DocNumbersBackfill;
use App\Billing\Console\FeeStateCommand;
use App\Billing\Console\ReopenUnpaidFeeCommand;
use App\Billing\Console\MonthNumbers;
use App\Billing\Console\StorageDaysCommand;
use App\Billing\Console\NudgeInvoices;
use App\Billing\Requisites\Console\ImportBanks;
use App\Billing\Console\TickBilling;
use App\Cars\Console\CollectValuesCommand;
use App\Cars\Console\MergeCatalogCommand;
use App\Http\Middleware\ActWindowBack;
use App\Http\Middleware\DebtFreezeGate;
use App\Http\Middleware\DemoReadOnly;
use App\Http\Middleware\DetailBack;
use App\Http\Middleware\DeviceGate;
use App\Http\Middleware\EnsureAbility;
use App\Http\Middleware\EnsureOfferEditable;
use App\Http\Middleware\EnsureOwn;
use App\Http\Middleware\EnsureParkManager;
use App\Http\Middleware\EnsureSection;
use App\Http\Middleware\Impersonated;
use App\Http\Middleware\KeepFlashInBackground;
use App\Http\Middleware\MarkInstalled;
use App\Http\Middleware\MarkPrefetch;
use App\Http\Middleware\NormalizeNumbers;
use App\Http\Middleware\ReadNoticesOnVisit;
use App\Http\Middleware\RedirectLegacyPaths;
use App\Http\Middleware\ResolveSurface;
use App\Http\Middleware\ScalarSearch;
use App\Http\Middleware\ServerTiming;
use App\Http\Middleware\SiteWall;
use App\Http\Middleware\Throttle;
use App\Http\Middleware\TouchSeen;
use App\Http\Middleware\TrackNoticeOpen;
use App\Http\Middleware\UseLinkedAccount;
use App\Live\Console\ListsCheck;
use App\Live\Console\ReleaseAnnounce;
use App\Live\SubscriberCookie;
use App\Logistics\Console\MergeCancelledCommand;
use App\Logistics\Console\PickupMailCommand;
use App\Logistics\Console\TidyCommand;
use App\Logistics\Console\TickCommand as LogisticsTick;
use App\Mail\Console\ArchiveStaleCandidates;
use App\Mail\Console\BackfillMail;
use App\Mail\Console\PriceMisses;
use App\Mail\Console\PurgeSentCommand;
use App\Mail\Console\ReadMail;
use App\Mail\Console\ReadSettledCommand;
use App\Mail\Console\RebuildChains;
use App\Mail\Console\ReconcileMail;
use App\Mail\Console\SyncMail;
use App\Mail\Console\WatchMail;
use App\Media\Console\CropPages;
use App\Media\Console\DocScans;
use App\Media\Console\MoveConversionsHot;
use App\Media\Console\RepairBytes;
use App\Media\Console\Restamp;
use App\Media\Console\TuneWatermarks;
use App\Media\Console\UnmarkPhotos;
use App\Offers\Console\AutoDraftsCommand;
use App\Offers\Console\UnsortedCommand;
use App\Offers\Console\BindingFromDocsCommand;
use App\Offers\Console\LettersRecheckCommand;
use App\Offers\Console\NudgeSuppliersCommand;
use App\Offers\Console\SupplierStepsCommand;
use App\Offers\Console\AgreementSyncCommand;
use App\Offers\Console\ReviveClosedCommand;
use App\Offers\Console\ReviveParkedCommand;
use App\Offers\Console\AuctionDealsCommand;
use App\Offers\Console\SupplierPhonesCommand;
use App\Offers\Console\SellFromStatementCommand;
use App\Offers\Console\NoPayoutsCommand;
use App\Offers\Console\CommissionOwnersCommand;
use App\Offers\Console\CommissionOwnersTidyCommand;
use App\Offers\Console\GarageBuyerLaterCommand;
use App\Offers\Console\OwnGarageCommand;
use App\Offers\Console\GarageCommissionCommand;
use App\Garage\Console\UnstickCommand;
use App\Offers\Console\ManagerDoneCommand;
use App\Garage\Console\HolderSaleCommand;
use App\Offers\Console\OwnerPassportsCommand;
use App\Offers\Console\LetterImagesCommand;
use App\Offers\Console\DealAgreementFixCommand;
use App\Offers\Console\DealCarDocsCommand;
use App\Offers\Console\DealReconcileCommand;
use App\Offers\Console\FillFromLettersCommand;
use App\Offers\Console\MigtorgArchive;
use App\Offers\Console\MigtorgDropOsago;
use App\Offers\Console\MigtorgSync;
use App\Offers\Console\PruneEmptyDrafts;
use App\Offers\Console\MoneyCloseCommand;
use App\Offers\Console\SovcomPaidCommand;
use App\Offers\Console\RepricesFromLettersCommand;
use App\Offers\Console\TickOffers;
use App\Offers\Console\ValuationsCommand;
use App\Offers\Console\SupplierVatCommand;
use App\Offers\Console\AutoAuthorCommand;
use App\Offers\Console\EndlessTermCommand;
use App\Offers\Share\Console\PreparePdfs;
use App\Park\Console\AcceptByLettersCommand;
use App\Park\Console\AutoRequestsCommand;
use App\Park\Console\CityMarksCommand;
use App\Park\Console\FindValuesCommand;
use App\Park\Console\PurgeLettersCommand;
use App\Park\Console\ReleaseByLettersCommand;
use App\Park\Console\RestoreLetterDocsCommand;
use App\Park\Console\SpbFactCommand;
use App\Park\Console\StoreByLettersCommand;
use App\Park\Console\TickPark;
use App\Push\Console\MakeKeys;
use App\Storage\Console\Gc;
use App\Storage\Console\Report;
use App\Support\Console\PerfDigestCommand;
use App\Support\Console\NetFailuresCommand;
use App\Support\Console\PerfPagesCommand;
use App\Support\Surface;
use App\Telegram\Console\Poll;
use App\Telegram\Console\SetProfile;
use App\Telegram\Messages\ServerError;
use App\Telegram\Offers\Console\Lane as OffersBotLane;
use App\Telegram\Offers\Console\Profile as OffersBotProfile;
use App\Telegram\Offers\Console\Run as OffersBotRun;
use App\Users\Console\CreateUser;
use App\Users\Console\SeedDemo;
use App\Users\Console\TelegramAvatars;
use App\Vendors\Console\ClaimDigestCommand;
use App\Vendors\Console\MailClaimRequestsCommand;
use App\WhatsApp\Console\Poll as WhatsAppPoll;
use App\WhatsApp\Console\Status as WhatsAppStatus;
use App\WhatsApp\Console\Test as WhatsAppTest;
use App\WhatsApp\Console\Tick as WhatsAppTick;
use App\Workflow\Console\RefillVendors;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [__DIR__.'/../routes/park.php', __DIR__.'/../routes/logistics.php', __DIR__.'/../routes/partner.php', __DIR__.'/../routes/crm.php', __DIR__.'/../routes/chat.php', __DIR__.'/../routes/mail.php', __DIR__.'/../routes/pay.php', __DIR__.'/../routes/tasks.php', __DIR__.'/../routes/web.php', __DIR__.'/../routes/auth.php'],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        PerfDigestCommand::class,
        \App\Chats\Console\NeedsCommand::class,
        \App\Chats\Console\StepAnswersCommand::class,
        \App\Support\Console\ReleaseOrphans::class,
        \App\Support\Console\IconsCommand::class,
        PerfPagesCommand::class,
        NetFailuresCommand::class,
        CollectValuesCommand::class,
        ListsCheck::class,
        ReleaseAnnounce::class,
        TelegramAvatars::class,
        CreateUser::class,
        TickOffers::class,
        PreparePdfs::class,
        AutoDraftsCommand::class,
        UnsortedCommand::class,
        FillFromLettersCommand::class,
        RepricesFromLettersCommand::class,
        MoneyCloseCommand::class,
        SovcomPaidCommand::class,
        DealCarDocsCommand::class,
        DealReconcileCommand::class,
        CommissionOwnersCommand::class,
        CommissionOwnersTidyCommand::class,
        GarageCommissionCommand::class,
        UnstickCommand::class,
        GarageBuyerLaterCommand::class,
        OwnGarageCommand::class,
        ManagerDoneCommand::class,
        HolderSaleCommand::class,
        OwnerPassportsCommand::class,
        LetterImagesCommand::class,
        BindingFromDocsCommand::class,
        NudgeSuppliersCommand::class,
        SupplierStepsCommand::class,
        FeeStateCommand::class,
        ReopenUnpaidFeeCommand::class,
        AgreementSyncCommand::class,
        ReviveClosedCommand::class,
        ReviveParkedCommand::class,
        AuctionDealsCommand::class,
        SupplierPhonesCommand::class,
        LettersRecheckCommand::class,
        SellFromStatementCommand::class,
        NoPayoutsCommand::class,
        PruneEmptyDrafts::class,
        MigtorgSync::class,
        MigtorgArchive::class,
        MigtorgDropOsago::class,
        ValuationsCommand::class,
        SupplierVatCommand::class,
        AutoAuthorCommand::class,
        EndlessTermCommand::class,
        RefillVendors::class,
        TickPark::class,
        StoreByLettersCommand::class,
        AcceptByLettersCommand::class,
        SpbFactCommand::class,
        AutoRequestsCommand::class,
        CityMarksCommand::class,
        ReleaseByLettersCommand::class,
        TickBilling::class,
        NudgeInvoices::class,
        ImportBanks::class,
        ClaimDigestCommand::class,
        MailClaimRequestsCommand::class,
        CloseMonthCommand::class,
        ClosePaidClaims::class,
        DocNumbersBackfill::class,
        MonthNumbers::class,
        StorageDaysCommand::class,
        LogisticsTick::class,
        MergeCancelledCommand::class,
        TidyCommand::class,
        PickupMailCommand::class,
        SyncMail::class,
        WatchMail::class,
        ReconcileMail::class,
        ReadMail::class,
        ReadSettledCommand::class,
        PriceMisses::class,
        PurgeSentCommand::class,
        RebuildChains::class,
        BackfillMail::class,
        ArchiveStaleCandidates::class,
        MakeKeys::class,
        RepairBytes::class,
        Restamp::class,
        UnmarkPhotos::class,
        CropPages::class,
        DocScans::class,
        TuneWatermarks::class,
        MoveConversionsHot::class,
        Gc::class,
        Report::class,
        Poll::class, SetProfile::class,
        OffersBotRun::class, OffersBotLane::class, OffersBotProfile::class,
        WhatsAppTick::class, WhatsAppTest::class, WhatsAppStatus::class, WhatsAppPoll::class,
        SyncAcquiring::class,
        \App\Billing\Receipts\Console\SellTransaction::class,
        \App\Billing\Receipts\Console\WatchReceipts::class,
        \App\Notifications\Console\RetryFailedNotices::class,
        \App\Billing\Registry\Console\RegistryCommand::class,
        BackfillPayLinks::class,
        SyncBank::class,
        WatchSbp::class,
        MatchByVinCommand::class,
        LinkCommand::class,
        HistoryCommand::class,
        BuyersFromStatementCommand::class,
        PerpetualSecret::class,
        SeedDemo::class,
        MergeCatalogCommand::class,
        DealAgreementFixCommand::class,
        PurgeLettersCommand::class,
        RestoreLetterDocsCommand::class,
        FindValuesCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo(fn () => Surface::current()->home());
        $middleware->alias(['ability' => EnsureAbility::class, 'section' => EnsureSection::class, 'park.manage' => EnsureParkManager::class, 'offer.edit' => EnsureOfferEditable::class, 'own' => EnsureOwn::class, 'wall' => SiteWall::class, 'throttle' => Throttle::class]);
        $middleware->prepend([ServerTiming::class, RedirectLegacyPaths::class, \App\Http\Middleware\LinkPreview::class, \App\Http\Middleware\B2bSession::class, MarkPrefetch::class, ScalarSearch::class]);
        // Поверхность и технические работы решаются до `auth`: гость на закрытой стоянке видит страницу, а не вход.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ResolveSurface::class);
        // Связанный аккаунт (`UseLinkedAccount`) — до поверхности: стена и уход «в свой дом» смотрят на того, кто работает на хосте.
        $middleware->prependToPriorityList(ResolveSurface::class, UseLinkedAccount::class);
        $middleware->web(append: [KeepFlashInBackground::class, NormalizeNumbers::class, UseLinkedAccount::class, ResolveSurface::class, SubscriberCookie::class, MarkInstalled::class, DetailBack::class, ActWindowBack::class, Impersonated::class, DeviceGate::class, TouchSeen::class, TrackNoticeOpen::class, ReadNoticesOnVisit::class, DemoReadOnly::class, DebtFreezeGate::class, \App\Http\Middleware\ToastLostErrors::class]);
        $middleware->encryptCookies(except: [SubscriberCookie::NAME, 'theme', MarkInstalled::COOKIE, 'xcar-reset']);
        // Уведомления провайдеров: подписи у ЮKassa нет, статус перечитывается по API (`PayController::hook`).
        $middleware->validateCsrfTokens(except: ['hooks/*', 'mail/unsubscribe/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Необработанное на запросе (страница 500) — владельцу в Telegram, одинаковое не чаще раза в 10 минут.
        $exceptions->reportable(fn (Throwable $e) => ServerError::report($e));
        // Временный сбой канала уведомления — ожидаемый повтор задания (`RetryDelivery`), а не ошибка: в лог ошибок его не пишем,
        // попытка и итог — в журнале доставки.
        $exceptions->dontReport(\App\Notifications\RetryDelivery::class);
        // Два сохранения одной машины в одну секунду: сторож (`Cars\Identity`) пропустил оба, второе упёрлось в индекс
        // машины (`cars`: номер убытка, VIN живой) или в «у машины одна продажа и одно хранение» — ошибка поля, как у
        // сторожа, а не 500.
        $exceptions->map(UniqueConstraintViolationException::class, function (UniqueConstraintViolationException $e) {
            // Поле — как в форме этой поверхности: у парковки номер убытка — `ref`.
            $ref = Surface::current() === Surface::Park ? 'ref' : 'claim_ref';
            [$field, $message] = match (true) {
                str_contains($e->getMessage(), 'cars_claim_ref_key_unique') => [$ref, 'Номер убытка уже у другой машины, обновите страницу'],
                str_contains($e->getMessage(), 'cars_vin_active_unique') => ['vin', 'VIN уже у другой машины, обновите страницу'],
                str_contains($e->getMessage(), 'offers_car_id_unique'), str_contains($e->getMessage(), 'park_vehicles_car_id_unique') => [$ref, 'Эту машину только что завели, обновите страницу'],
                default => [null, null],
            };

            return $field ? ValidationException::withMessages([$field => $message]) : $e;
        });
        // Адрес с номером вне int или не числом (`/purchases/1/2610051284` — номер предложения вместо машины закупки, старые
        // ссылки, боты): привязка модели роняла запрос 500 на SQL. На чтении это просто «нет такой страницы».
        // Подмена до отчёта и вида: 404 в лог не пишется, лишнего шума нет.
        $exceptions->map(QueryException::class, fn (QueryException $e) => request()->isMethodSafe() && in_array($e->getCode(), ['22003', '22P02'], true)
            ? new NotFoundHttpException(previous: $e) : $e);
    })->create();
