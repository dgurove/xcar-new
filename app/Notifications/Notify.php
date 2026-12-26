<?php

namespace App\Notifications;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Events\InvoiceIssued;
use App\Billing\Events\InvoiceOverdue;
use App\Billing\Events\InvoiceShown;
use App\Billing\Events\OnlinePaymentTrouble;
use App\Billing\Events\PaidOnline;
use App\Billing\Events\PaymentClaimed;
use App\Billing\Events\PaymentConfirmed;
use App\Billing\Events\PaymentRecorded;
use App\Billing\Events\PaymentRejected;
use App\Billing\FeeGate;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Chats\AuthorKind;
use App\Chats\Events\ChatMessagePosted;
use App\Chats\ManagerSays;
use App\Chats\Presence;
use App\Chats\StepAsk;
use App\Garage\Car as GarageCar;
use App\Mail\CandidateState;
use App\Mail\Events\MessageSent;
use App\Mail\Scope;
use App\Offers\Actions\NotifyViewers;
use App\Offers\Actions\ShowToManager;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\Estimate;
use App\Offers\Events\BidAccepted;
use App\Offers\Events\BidPlaced;
use App\Offers\Events\CounterAnswered;
use App\Offers\Events\CounterOffered;
use App\Offers\Events\EstimateGiven;
use App\Offers\Events\EstimateRejected;
use App\Offers\Events\EstimatesAsked;
use App\Offers\Events\EstimatesClosed;
use App\Offers\Events\EstimateTaken;
use App\Offers\Events\InterestRegistered;
use App\Offers\Events\OfferPublished;
use App\Offers\Events\OffersShown;
use App\Offers\Handover;
use App\Offers\Jobs\RetractEstimateNotices;
use App\Offers\OfferViewer;
use App\Park\City;
use App\Park\Events\BuyerFormSubmitted;
use App\Park\Events\CandidateArrived;
use App\Park\Events\DropoffFormSubmitted;
use App\Park\Events\LetterArrived;
use App\Park\Events\ReleasedWithoutQr;
use App\Park\Events\VehicleAccepted;
use App\Park\Events\VehicleReleased;
use App\Park\Events\VehicleSold;
use App\Park\Request as ParkRequest;
use App\Park\RequestState;
use App\Park\VehicleState;
use App\Telegram\Jobs\NotifyOwner;
use App\Telegram\Messages\BuyerJoined as BuyerJoinedMessage;
use App\Telegram\Messages\DealBuyer;
use App\Telegram\Messages\InvoiceNeeded as InvoiceNeededMessage;
use App\Telegram\Messages\ManagerJoined as ManagerJoinedMessage;
use App\Telegram\Messages\OnlinePayment as OnlinePaymentMessage;
use App\Telegram\Messages\PaymentClaimed as PaymentClaimedMessage;
use App\Telegram\Messages\RosTransferDue;
use App\Users\Actions\AddPerson;
use App\Users\Events\AccessDecided;
use App\Users\Events\BuyerJoined;
use App\Users\Events\ManagerJoined;
use App\Users\Role;
use App\Users\User;
use App\Vendors\DealFormat;
use App\Workflow\Events\StageDue;
use App\Workflow\Events\StageEntered;
use App\Workflow\Position;
use App\Workflow\Presets\Route;
use App\Workflow\Requirement;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Кому что рассказать, когда в офферах что-то произошло. */
final class Notify
{
    /** Вопрос менеджеру в чате, когда спрашиваем согласие (`stageEntered`). */
    // Без «ты» и «вы» (11.11.2026, владелец): было «Привет, подтверждаешь? Берём?».
    public const CONSENT_ASK = 'Привет, берём в работу?';

    public function subscribe(Dispatcher $events): array
    {
        return [
            OfferPublished::class => 'offerPublished',
            BidAccepted::class => 'bidAccepted',
            CounterOffered::class => 'counterOffered',
            CounterAnswered::class => 'counterAnswered',
            EstimatesAsked::class => 'estimatesAsked',
            EstimateGiven::class => 'estimateGiven',
            EstimateRejected::class => 'estimateRejected',
            EstimateTaken::class => 'estimateTaken',
            EstimatesClosed::class => 'estimatesClosed',
            InterestRegistered::class => 'interest',
            OffersShown::class => 'offersShown',
            StageEntered::class => 'stageEntered',
            StageDue::class => 'stageDue',
            ChatMessagePosted::class => 'chat',
            BuyerJoined::class => 'buyerJoined',
            ManagerJoined::class => 'managerJoined',
            AccessDecided::class => 'accessDecided',
            CandidateArrived::class => 'candidateArrived',
            LetterArrived::class => 'parkMail',
            VehicleSold::class => 'parkSold',
            VehicleAccepted::class => 'parkHandled',
            VehicleReleased::class => 'parkHandled',
            BuyerFormSubmitted::class => 'parkBuyerForm',
            DropoffFormSubmitted::class => 'parkDropoffForm',
            ReleasedWithoutQr::class => 'parkWithoutQr',
            InvoiceOverdue::class => 'invoiceOverdue',
            InvoiceIssued::class => 'invoiceIssued',
            InvoiceShown::class => 'invoiceIssued',
            PaymentClaimed::class => 'paymentClaimed',
            PaymentConfirmed::class => 'paymentConfirmed',
            PaymentRejected::class => 'paymentRejected',
            PaymentRecorded::class => 'paymentRecorded',
            PaidOnline::class => 'paidOnline',
            OnlinePaymentTrouble::class => 'onlinePaymentTrouble',
            MessageSent::class => 'letterSent',
            BidPlaced::class => 'bidPlaced',
        ];
    }

    /**
     * Админам — что произошло, без того, кто это сделал (18.11.2026, владелец: «своих не присылать»). Массовое с `batchKey` —
     * пачкой (`Batch`).
     */
    public static function toStaff(Notice $notice, ?User $by = null): void
    {
        Batch::send(User::withRole(Role::Admin)->get()->reject(fn (User $u) => $by && $u->is($by)), $notice);
    }

    /**
     * Ход сделки, письма по ней и её деньги — тем, кто ведёт сделки (`dealStaff`), без автора. Цены, подтверждения, оценки, люди —
     * `toStaff`, админам.
     */
    public static function toDeals(Notice $notice, ?User $by = null): void
    {
        Batch::send(self::dealStaff()->reject(fn (User $u) => $by && $u->is($by)), $notice);
    }

    /** Кто ведёт сделки: админы и модераторы (24.11.2026, владелец: модераторы ведут сделку целиком — письма, ход, деньги сделки). */
    public static function dealStaff(): Collection
    {
        return User::withRole(Role::Admin, Role::Moderator)->whereNull('rejected_at')->where('is_demo', false)->get();
    }

    /**
     * Наше письмо поставщику по идущей сделке и доп. просьба (18.11.2026, начальник: «даже когда отправлено письмо или доп.
     * запрос») — админам, кроме автора.
     */
    public function letterSent(MessageSent $e): void
    {
        $message = $e->message->loadMissing(['account', 'thread.offer.deal', 'author']);
        $offer = $message->thread?->offer;
        if (! $offer || $message->account?->scope !== Scope::Offers || ! $message->isOutgoing()
            || (! $offer->deal?->isActive() && empty($message->requests))) {
            return;
        }
        self::toDeals(DealEventNotice::ourLetter($offer, $message, $message->author), $message->author);
    }

    /** Новое подтверждение менеджера — админам («Подтверждения и приём»). */
    public function bidPlaced(BidPlaced $e): void
    {
        self::toStaff(DealEventNotice::bidPlaced($e->bid, $e->byStaff ? $e->by : $e->bid->user), $e->by);
    }

    /**
     * Покупатель прошёл по ссылке: менеджеру — в ленту и push, сотрудникам — лента, пуш и Telegram. С 01.12.2026 (владелец: «бесит,
     * отправляется до того, как менеджер вводит данные»; «нормально: такая-то сделка, указан такой-то покупатель, менеджер такой-то»)
     * — после коммита: без имени («Новый покупатель» по скану, `AddPerson::UNNAMED`) — ничего, скажем, когда имя встанет
     * (`buyerNamed`); стоит в договоре сделки — сообщение о сделке (`dealBuyer` из `SaveDealContract`), а не о человеке.
     */
    public function buyerJoined(BuyerJoined $e): void
    {
        $id = $e->user->id;
        $self = $e->invite->manual && auth()->id() === $e->user->manager_id;
        DB::afterCommit(function () use ($id, $self) {
            $user = User::with('manager', 'party')->find($id);
            if (! $user || $user->name === AddPerson::UNNAMED) {
                return;
            }
            // Завёл сам менеджер («Ввести данные», «Новый покупатель», скан паспорта — `invites.manual`) — сообщать ему не о чем
            // (11.11.2026); админ за него (CRM, сделка менеджера — ссылка всё равно от имени менеджера) — сказать надо.
            if (! $self) {
                $user->manager?->notify(new BuyerJoinedNotice($user));
            }
            self::buyerToStaff($user);
        });
    }

    /** Покупатель «Новый покупатель» получил имя (`SaveBuyerData::renameBuyer`): тогда и говорим — о сделке или о человеке. */
    public static function buyerNamed(User $user): void
    {
        $deal = Deal::active()->whereHas('contract', fn ($c) => $c->where('buyer_user_id', $user->id))->latest('id')->first();
        $deal ? self::dealBuyer($deal, $user) : self::buyerToStaff($user);
    }

    /** Новый покупатель не по сделке — сотрудникам «Сахиб Галимов завёл покупателя» (по сделке — `dealBuyer`). */
    private static function buyerToStaff(User $user): void
    {
        if (DealContract::where('buyer_user_id', $user->id)->exists()) {
            return;
        }
        Notification::send(User::withRole(Role::Admin)->get(), new StaffNotice(new BuyerJoinedMessage($user->loadMissing('manager')), 'people', 'Новый покупатель', loud: false));
    }

    /**
     * Покупатель по сделке (01.12.2026): «Покупатель по сделке: Tenet T7, 2025 — Иван Петров, менеджер Сахиб Галимов», тем, кто ведёт
     * сделки, без автора. Без имени — молчим: скажем, когда оно встанет (`buyerNamed`).
     */
    public static function dealBuyer(Deal $deal, User $buyer, bool $changed = false): void
    {
        if ($buyer->name === AddPerson::UNNAMED || ! $deal->isActive()) {
            return;
        }
        self::toDeals(new StaffNotice(new DealBuyer($deal->loadMissing('offer', 'buyer'), $buyer->loadMissing('party'), $changed),
            'people', $changed ? 'Сменился покупатель' : 'Покупатель по сделке', loud: false), auth()->user());
    }

    /** Менеджер пришёл по ссылке админа — владельцу строка в Telegram. */
    public function managerJoined(ManagerJoined $e): void
    {
        Notification::send($this->staff(), new StaffNotice(new ManagerJoinedMessage($e->user), 'people', 'Новый менеджер', loud: false));
    }

    public function accessDecided(AccessDecided $e): void
    {
        if ($e->approved) {
            $e->user->notify(new AccessOpenedNotice);
        }
    }

    /**
     * Новое предложение — тем, чья волна показа уже наступила (остальным напишут часы, NotifyViewers::due).
     * Снова в продаже (менеджер отказался) — снова всем, кто видит: отметки «писали» сбрасываются.
     * Вышло слотом — сразу не пишем: часы тем же тиком соберут слот в одно уведомление на человека.
     */
    public function offerPublished(OfferPublished $e): void
    {
        OfferViewer::where('offer_id', $e->offer->id)->update(['notified_at' => null, 'closing_reminded_at' => null, 'last_reminded_at' => null]);
        if (! $e->slot) {
            app(NotifyViewers::class)($e->offer);
        }
    }

    /** Покупателям — одно уведомление на пачку: «открыл вам 3 автомобиля». */
    public function offersShown(OffersShown $e): void
    {
        foreach ($e->fresh as $buyerId => $offerIds) {
            User::find($buyerId)?->notify(new OffersShownNotice($e->manager, $offerIds));
        }
    }

    public function bidAccepted(BidAccepted $e): void
    {
        // Сделка этого подтверждения, а не машины: у параллельной (07.11.2026) идущая — чужая, её номер и сумма ему ни о чём.
        $deal = Deal::where('bid_id', $e->bid->id)->live()->latest('id')->first();
        if ($deal) {
            // «Себе» (08.12.2026): `user_id` — кто внёс, а не держатель: «Ваше подтверждение принято» ему не о чем.
            if (! $e->bid->isOurs()) {
                $e->bid->user->notify(new BidAcceptedNotice($deal->load('offer')));
            }
            self::toDeals(DealEventNotice::dealOpened($deal->load('buyer'), $e->by), $e->by);
        }
    }

    /** Контрпредложение (26.10.2026): менеджеру — что предложили, админам — его ответ. */
    public function counterOffered(CounterOffered $e): void
    {
        $e->bid->loadMissing('user', 'offer')->user?->notify(new CounterOfferedNotice($e->bid));
    }

    public function counterAnswered(CounterAnswered $e): void
    {
        // Ответил за менеджера сам админ — ему не звонить.
        Notification::send($this->staff()->reject(fn (User $u) => $u->is($e->by)), new CounterAnsweredNotice($e->bid->load('offer', 'user'), $e->agreed, $e->stuck));
    }

    /** Оценка менеджером (11.10.2026): просьба — менеджеру, оценка — админам, решение — снова менеджеру. */
    public function estimatesAsked(EstimatesAsked $e): void
    {
        // Пачка (22.11.2026): менеджеру одно уведомление на всю — его шлёт `OfferEstimateController::storeMany`.
        if ($e->pack) {
            return;
        }
        foreach ($e->estimates as $estimate) {
            $estimate->loadMissing('user')->user?->notify(new EstimateAskedNotice($estimate));
        }
    }

    public function estimateGiven(EstimateGiven $e): void
    {
        Notification::send($this->staff(), new EstimateGivenNotice($e->estimate->loadMissing('offer', 'user')));
    }

    /** Отказ от оценки — админам тихо (`DeclineEstimate` зовёт напрямую). */
    public function estimateDeclined(Estimate $estimate): void
    {
        Notification::send($this->staff(), new EstimateDeclinedNotice($estimate));
    }

    public function estimateRejected(EstimateRejected $e): void
    {
        $e->estimate->loadMissing('offer', 'user')->user?->notify(new EstimateRejectedNotice($e->estimate));
    }

    public function estimateTaken(EstimateTaken $e): void
    {
        $e->estimate->loadMissing('offer', 'user')->user?->notify(new EstimateTakenNotice($e->estimate));
    }

    /** Просьбу закрыли — «Оцените» у менеджеров стирается из ленты и Telegram. */
    public function estimatesClosed(EstimatesClosed $e): void
    {
        RetractEstimateNotices::dispatch($e->estimateIds, $e->userIds, '/offers/'.$e->offer->number);
    }

    /**
     * Интерес покупателя — его менеджеру: ему связаться с покупателем. Сотрудникам об интересе не пишем (30.10.2026,
     * владелец: «уведомления — это что-то важное», интерес за день он разбирает разом — «Галерея → Отклики»).
     */
    public function interest(InterestRegistered $e): void
    {
        $interest = $e->interest->load('offer', 'user');
        if ($interest->placed_by || ! $interest->user->isBuyer()) {
            return;
        }
        $interest->user->manager?->notify(new BuyerInterestNotice($interest));
    }

    /**
     * Ход менеджера: `YourTurnNotice` и сообщение площадки в чате сделки с кнопками шага (`Chats\StepAsk`; 06.11.2026 — только
     * «Привет, подтверждаешь? Берём?» на согласии, владелец: «чтобы они точно увидели»; 10.11.2026 — на каждом шаге, с кнопками:
     * «пишут в чат, а не кнопку жмут»). Одна дверь для всех мест, где у менеджера встаёт просьба.
     */
    public static function yourTurn(User $buyer, Requirement $requirement): void
    {
        $buyer->notify(new YourTurnNotice($requirement->load('offer')));
        StepAsk::post($requirement);
    }

    public function stageEntered(StageEntered $e): void
    {
        if ($e->quiet) {
            return;
        }
        $deal = $e->deal ?? $e->offer->deal()->with('buyer')->first();
        // Дошли до оплаты без счёта (`EnterStage`): счета ставятся сами, так что ход наш — только когда гаражной не вписана
        // доля или счёт не встал (сотрудникам и владельцу — словами того, что нужно); ПРАЙМ без покупателя — ход менеджера.
        $position = $deal?->isActive() ? Position::where('offer_id', $e->offer->id)->where('track', Track::Sale)->with('stage.exits')->first() : null;
        if ($position?->awaitsInvoice()) {
            $this->invoiceNeeded($deal->setRelation('offer', $e->offer), $position->gap());
        } elseif ($position && $e->to->isPayStep() && $deal->buyer && in_array($deal->invoiceGap(), ['buyer', 'passport'], true)) {
            $deal->setRelation('offer', $e->offer)->buyer->notify(new BuyerNeededNotice($deal, $deal->invoiceGap() === 'passport'));

            return;
        }
        // Альфа оплачена — теперь можно забирать (10.10.2026): тому, кто забирает, контакт и адрес.
        // «Оплата получена» шага подбора — не она: ТС к тому времени давно забрали.
        if ($deal?->prepaid_at && $e->exit && $e->offer->vendor?->pay_before_pickup && ! FeeGate::isStep($e->from)
            && in_array(mb_strtolower(trim($e->exit->label)), ['оплата получена', 'поставщику оплачено', mb_strtolower(Route::SUPPLIER_PAID)], true)) {
            $this->pickupOpened($deal->setRelation('offer', $e->offer));
        }
        // Каркаде: поставщик согласовал заявку — теперь можно забирать (11.10.2026), до того менеджер только ждал.
        if ($deal && $e->exit && $e->offer->vendor?->deal_format === DealFormat::Wholesale
            && str_starts_with(mb_strtolower(trim($e->exit->label)), 'поставщик согласовал') && $deal->refresh()->agreed_at) {
            $this->pickupOpened($deal->setRelation('offer', $e->offer));
        }
        // Менеджер дал согласие (Альфа) — сотрудникам ответить поставщику «актуально» (27.10.2026).
        if ($deal && $e->exit?->takes() && $e->to->isLetterStep()) {
            // Нажал за менеджера сам сотрудник — ему не звонить (28.10.2026).
            Notification::send(self::dealStaff()->reject(fn (User $u) => $u->is($e->by)), new ConsentGivenNotice($deal->load(['offer', 'buyer'])));
        } elseif ($deal?->isActive() && $deal->buyer && $e->by?->is($deal->buyer) && ! $position?->awaitsInvoice()
            && ($e->to->isLetterStep() || $e->to->waits_for === WaitsFor::Us)) {
            // Менеджер сделал своё, и ход наш (заполнил реквизиты — письмо страховой, приложил, забрал): громко сотрудникам
            // (05.11.2026, владелец: «вот тут уведомление уместно» — вместо каждого нового подтверждения). Нажал за него
            // сотрудник — `by` не менеджер, никому. Счёт не встал — своё `invoiceNeeded` выше.
            Notification::send(self::dealStaff(), new OurTurnNotice($deal->load(['offer', 'buyer']), $e->to, $e->exit));
        } elseif ($deal?->isActive() && $e->by && ! $e->letter && $e->track === Track::Sale) {
            // Остальные шаги — админам строкой (18.11.2026, начальник: «и когда мы действие сделали, и когда другие»): менеджер
            // нажал шаг, после которого ждём его или поставщика; сотрудник сдвинул шаг — коллегам. Система (часы) — нет.
            $deal->setRelation('offer', $e->offer);
            self::toDeals($e->by->is($deal->buyer)
                ? DealEventNotice::managerStep($deal, $e->to, $e->exit, $e->by, $position?->waitsFor())
                : DealEventNotice::stageMoved($deal, $e->to, $e->exit, $e->by, $position?->waitsFor()), $e->by);
        }
        // Шаг сдвинул админ галкой в «Показать менеджеру» — его ход уходит в том же уведомлении (`Offers\Actions\Disclose`).
        if (! $deal?->buyer || $e->letter) {
            return;
        }
        $requirement = Requirement::where('deal_id', $deal->id)->where('stage_id', $e->to->id)->whereNull('done_at')->latest()->first();
        // Поставщик согласовал, а забирает сам менеджер — сразу с кем говорить и куда ехать (04.10.2026).
        $agreed = $e->exit && str_starts_with(mb_strtolower($e->exit->label), 'поставщик согласовал');
        if ($requirement && $e->back && $e->by?->is($deal->buyer)) {
            // Менеджер сам убрал свой файл, и шаг вернулся ждать его (`RemoveManagerFile`): «Ваш ход» самому себе не шлём.
        } elseif ($requirement) {
            self::yourTurn($deal->buyer, $requirement);
        } elseif ($agreed && $deal->buyerPicksUp() && ($handover = Handover::for($deal->setRelation('offer', $e->offer)))->open
            && $handover->park?->state !== VehicleState::Stored) {
            $deal->buyer->notify(new HandoverNotice($deal, $handover));
        } elseif ($e->from?->block_id !== $e->to->block_id && $e->to->loadedExits()->isEmpty() && $deal->created_at->lt(now()->subMinute())) {
            // Наши этапы менеджеру не пересказываем (18.11.2026, владелец: «им должно быть всё равно, что мы там внутри делаем»):
            // строкой ленты — только конец пути («Сделка закрыта»); его ход идёт «Ваш ход» выше.
            $deal->buyer->notify(new DealStepNotice($deal->load('offer'), $e->to));
        }
    }

    /**
     * Счёт за ТС оплачен целиком, а деньги надо переслать поставщику (Альфа: Р.О.С. с 10.10.2026, ПРАЙМ с 18.10.2026) —
     * сотрудникам громко и владельцу в Telegram.
     */
    private function rosPaid(Invoice $i): void
    {
        $deal = $i->deal_id ? $i->deal : null;
        if ($i->direction !== 'issued' || $i->state !== InvoiceState::Paid || ! $deal?->schemeOf()->paysCar()
            || $i->seller !== $deal->seller() || ! $deal->offer?->vendor?->pay_before_pickup) {
            return;
        }
        $i->load(['party', 'deal.offer.vendor']);
        Notification::send(self::dealStaff(), MoneyNotice::rosReceived($i)->withTelegram(new RosTransferDue($i)));
    }

    /**
     * Можно забирать: менеджеру сделки, что забирает сам, — контакт владельца (его вывоз в логистике до того молчал,
     * `NotifyLogistics::assigned`). Остальным исполнителям задача сама показывает, что уже можно.
     */
    private function pickupOpened(Deal $deal): void
    {
        // Машина стоит на нашей парковке — менеджеру пишет «Можно забирать с парковки» с пропуском (`SyncParkRelease`),
        // второе «Можно забирать» с тем же было бы дублем.
        if ($deal->buyerPicksUp() && ($handover = Handover::for($deal))->open && $handover->park?->state !== VehicleState::Stored) {
            $deal->buyer?->notify(new HandoverNotice($deal, $handover));
        }
    }

    public function stageDue(StageDue $e): void
    {
        $stage = $e->position->stage;
        if ($e->position->waitsFor() === WaitsFor::Manager) {
            // Менеджеру — пока его просьба на этапе не выполнена: ответил — напоминать не о чем.
            $deal = $e->offer->deal()->with('buyer')->first();
            if ($deal?->buyer && Requirement::where('deal_id', $deal->id)->where('stage_id', $stage->id)->whereNull('done_at')->exists()) {
                $deal->buyer->notify(new StageDueNotice($e->offer, $e->position, $e->overdue, $deal->id));
            }
        }
        // Сотрудникам сроки этапов не шлются (07.11.2026, владелец: «уведомления — только где нужен я»; по журналу доставки
        // админы открывали 1–2 % «Срок подходит / вышел»): горящее — задачами (`App\Tasks`, 13.12.2026:
        // просрочено — красным и одним пушем в срок), утренней сводки больше нет.
    }

    /**
     * Каждое сообщение — пушем (первое непрочитанное — ещё в ленту и на почту); тому, у кого
     * этот чат сейчас на экране (Chat presence), — ничего: он его уже видит.
     */
    public function chat(ChatMessagePosted $e): void
    {
        $chat = $e->message->chat;
        // Каждое сообщение чата — и ход менеджера от площадки (`StepAsk`: «Привет, нужно указать покупателя», счёт вложением) —
        // уведомлением чата, а значит и в Telegram целиком (16.11.2026, владелец: «всё, что ему в чат приходит, — в телегу»); короткое
        // «Указать покупателя: …» у `YourTurnNotice` в Telegram тогда не идёт (`YourTurnNotice::via`).
        // Вопрос «Когда покупатель сможет подписать?» (`ask`) приходит в Telegram своим `SigningTimeNotice` — с кнопкой «Выбрать
        // время»: тот же вопрос вторым сообщением не шлём.
        if ($e->message->ask && ! $e->message->author_id) {
            return;
        }
        // Ход сделки сообщением менеджера (`ManagerSays`, 03.12.2026: ответ на шаг, доп. запрос, вывоз…) — о событиях сделки свои
        // уведомления, пуша чата нет.
        if (ManagerSays::is($e->message)) {
            return;
        }
        if ($e->message->author_kind === AuthorKind::Participant) {
            // Вторая сторона: менеджер покупателя или сотрудники площадки.
            // Сотрудники площадки — админы и модераторы: модератор ведёт сделки и чат с менеджером (17.11.2026).
            $to = $chat->manager_id ? collect([$chat->manager])->filter() : User::withRole(Role::Admin, Role::Moderator)->get();
            $notice = new ChatNotice($e->message, true, $chat->unread_for_staff === 1);
        } else {
            $to = collect([$chat->user])->filter();
            $notice = new ChatNotice($e->message, false, $chat->unread_for_user === 1);
        }
        Notification::send($to->reject(fn (User $u) => Presence::viewing($chat, $u)), $notice);
    }

    /**
     * Новая цепочка «Из писем». Парковка — управляющим её города в ленту, пуш и Telegram. CRM — модераторам
     * с почтой «Новое из писем», пока цепочка ждёт (завели раньше, чем ушло, — не шлём).
     */
    public function candidateArrived(CandidateArrived $e): void
    {
        $c = $e->candidate;
        if ($c->scope === Scope::Park) {
            // Заявку уже завела почта — уведомление о ней, со ссылкой на дело, а не в «Из писем».
            $request = $c->vehicle_id ? ParkRequest::where('vehicle_id', $c->vehicle_id)->whereIn('state', RequestState::open())->latest('id')->first() : null;
            // Город — ТС заявки или своей цепочки (`Park\CityGuess`); не уверены — управляющим всех городов.
            Notification::send($this->parkManagers($request ? $request->vehicle?->city_id : $c->city_id), $request ? ParkNotice::arrived($request) : ParkNotice::letter($c));

            return;
        }
        $c = $c->fresh();
        $moderators = User::withRole(Role::Moderator)->get()->filter->canCrmMail();
        // Письмо само стало черновиком (`AutoOffer`) — о черновике, а не «завести из писем».
        if ($c?->state === CandidateState::Promoted && ($offer = $c->offer) && $offer->isAutoDraft()) {
            Notification::send($moderators, new OfferDraftNotice($offer->load('vendor')));

            return;
        }
        if ($c?->state !== CandidateState::New) {
            return;
        }
        Notification::send($moderators, new OfferLetterNotice($c));
    }

    /** Письмо в ветку привязанной ТС — управляющим её города (исполнителя у заявки нет с 10.10.2026). */
    public function parkMail(LetterArrived $e): void
    {
        Notification::send($this->parkManagers($e->vehicle->city_id), ParkNotice::mail($e->vehicle, $e->message));
    }

    /** Продано: управляющим города ТС. */
    public function parkSold(VehicleSold $e): void
    {
        $v = $e->vehicle->load(['vendor']);
        Notification::send($this->parkManagers($v->city_id), ParkNotice::sold($v, $e->message));
    }

    /** Покупатель заполнил анкету: управляющим города — прочитать ответ страховой и подтвердить. */
    public function parkBuyerForm(BuyerFormSubmitted $e): void
    {
        $v = $e->pass->vehicle->load([]);
        Notification::send($this->parkManagers($v->city_id), ParkNotice::buyerForm($v, $e->pass->name, $e->pass->pickup_on));
    }

    /** Собственник заполнил анкету на сдачу: управляющим города — кого и когда ждать. */
    public function parkDropoffForm(DropoffFormSubmitted $e): void
    {
        $v = $e->pass->vehicle->load([]);
        Notification::send($this->parkManagers($v->city_id), ParkNotice::dropoffForm($v, $e->pass->bringer(), $e->pass->pickup_on));
    }

    /**
     * Управляющий принял или выдал ТС — администраторам парковки строкой в ленту и в Telegram (владелец 09.10.2026: о
     * заявках админам не надо, «максимум о том, что управляющий выдал или принял»). Сами админы себе не пишут; выдача по
     * письмам и откаты (без заявки) — не действие управляющего.
     */
    public function parkHandled(VehicleAccepted|VehicleReleased $e): void
    {
        if (! $e->request || ! $e->by?->isParking() || $e->by->isParkAdmin()) {
            return;
        }
        $v = $e->vehicle->load(['vendor', 'yard']);
        $released = $e instanceof VehicleReleased;
        // Сведения, а не дело (07.11.2026, владелец): строкой в ленте, без пуша и Telegram.
        Batch::send(User::withRole(Role::ParkAdmin)->whereNotNull('approved_at')->get(), ParkNotice::handled($v, $e->by, $released));
    }

    public function parkWithoutQr(ReleasedWithoutQr $e): void
    {
        NotifyOwner::dispatch(new \App\Telegram\Messages\ReleasedWithoutQr($e->vehicle->load(['vendor']), $e->by, $e->reason), park: true);
    }

    /**
     * Просроченный счёт: CRM — админам, парковки — управляющим её города и админам. Владельцу в Telegram — нет (18.10.2026,
     * владелец: сводки там «бесят, бесполезные»); кнопка «Оплачен» у прежних сообщений работает (`UpdateHandler`).
     */
    public function invoiceOverdue(InvoiceOverdue $e): void
    {
        $invoice = $e->invoice->load(['party', 'vehicle', 'deal.offer']);
        if (! $invoice->park) {
            Notification::send($this->moneyStaff($invoice), MoneyNotice::overdue($invoice));

            return;
        }
        Notification::send($this->parkStaff(City::ofInvoice($invoice))->filter->parkMoney(), ParkNotice::overdue($invoice));
    }

    /** Счёт по сделке выставлен — менеджеру сделки (платит он или его покупатель — всё равно ему). */
    public function invoiceIssued(InvoiceIssued|InvoiceShown $e): void
    {
        $i = $e->invoice;
        // Счёт сделки менеджер узнаёт, когда его отправил сотрудник (`InvoiceShown`, 16.11.2026), а не когда он встал.
        if ($i->isOwed() || ! $i->deal_id || ! $i->shown_at) {
            return;
        }
        $i->load(['party', 'deal.offer', 'deal.buyer']);
        // Счёт уходит в чат (`ShowToManager::toChat`: комиссия ссылкой с 18.11.2026, счёт-документ с PDF с 25.11.2026): уведомление
        // чата и есть это.
        if (ShowToManager::chats($i)) {
            return;
        }
        // Деньги по сделке уже пришли (зачёт по VIN, 12.11.2026) — счёт закрывается ими сам, «оплатить» менеджеру не пишем.
        if ($i->deal?->credited() > 0) {
            return;
        }
        $i->deal?->buyer?->notify(MoneyNotice::invoiceIssued($i));
    }

    /** Менеджер сообщил об оплате: сотрудникам в ленту, владельцу в Telegram с «Поступило». */
    public function paymentClaimed(PaymentClaimed $e): void
    {
        $p = $e->payment->load(['invoice.party', 'invoice.deal.offer', 'invoice.deal.buyer']);
        // Приложивший за менеджера сам себе не нужен (05.12.2026).
        Notification::send($this->moneyStaff($p->invoice)->reject(fn (User $u) => $u->is($e->by)), MoneyNotice::claimed($p, $e->by)->withTelegram(new PaymentClaimedMessage($p, $e->by)));
    }

    public function paymentConfirmed(PaymentConfirmed $e): void
    {
        // «Перевести Альфе» шлёт `paymentRecorded`: подтверждение заявки — тоже запись оплаты, второй раз не надо.
        $p = $e->payment->load(['invoice.party', 'invoice.deal.offer', 'invoice.deal.buyer']);
        ($p->invoice->deal?->buyer ?? GarageCar::ofInvoice($p->invoice)?->manager)?->notify(MoneyNotice::paymentConfirmed($p));
        $p->invoice->deal?->offer && self::toDeals(DealEventNotice::paymentDecided($p, true, $e->by), $e->by);
    }

    public function paymentRejected(PaymentRejected $e): void
    {
        $p = $e->payment->load(['invoice.party', 'invoice.deal.offer', 'invoice.deal.buyer']);
        ($p->invoice->deal?->buyer ?? GarageCar::ofInvoice($p->invoice)?->manager)?->notify(MoneyNotice::paymentRejected($p));
        $p->invoice->deal?->offer && self::toDeals(DealEventNotice::paymentDecided($p, false, $e->by), $e->by);
    }

    /** Оплата записана: счёт Р.О.С. оплачен — перевести поставщику (`rosPaid`). */
    public function paymentRecorded(PaymentRecorded $e): void
    {
        $this->rosPaid($e->invoice);
    }

    /** Оплатили по ссылке: менеджеру счёта, сотрудникам в «Деньги», владельцу строкой в Telegram (05.10.2026: «непонятно, оплатили или нет»). */
    public function paidOnline(PaidOnline $e): void
    {
        $p = $e->payment->load(['invoice.party', 'invoice.deal.offer', 'invoice.deal.buyer']);
        ($p->invoice->deal?->buyer ?? GarageCar::ofInvoice($p->invoice)?->manager)?->notify(MoneyNotice::paidOnline($e->link, $p));
        $attempt = AcquiringPayment::where('payment_id', $p->id)->with('link.invoice')->first();
        Notification::send($this->moneyStaff($p->invoice), MoneyNotice::paidOnlineStaff($e->link, $p)->withTelegram($attempt ? new OnlinePaymentMessage($attempt, 'paid') : null));
    }

    /**
     * Банк отклонил оплату — менеджеру счёта (он скажет покупателю); переплата и непробитый чек — сотрудникам в ленту
     * и владельцу в Telegram: вернуть деньги и разобраться с чеком может только он.
     */
    public function onlinePaymentTrouble(OnlinePaymentTrouble $e): void
    {
        $a = $e->attempt->load(['link.invoice.party', 'link.invoice.deal.offer', 'link.invoice.deal.buyer']);
        $i = $a->link->invoice;
        if ($e->what === 'declined') {
            ($i->deal?->buyer ?? GarageCar::ofInvoice($i)?->manager)?->notify(MoneyNotice::declined($a));

            return;
        }
        Notification::send($this->moneyStaff($i), MoneyNotice::onlineTroubleStaff($a, $e->what)->withTelegram(new OnlinePaymentMessage($a, $e->what)));
    }

    /** Люди парковки; с городом объекта — только те, кому он виден (`Park\City`: администраторы и управляющие без города — все). */
    /**
     * Заявки, письма, звонки, сроки, продажа и анкета — управляющим (роль «Парковка») своего города, не администраторам
     * парковки (владелец 09.10.2026); им — только «управляющий принял / выдал» (`parkHandled`). Управляющего у города нет
     * (новая парковка, роль сняли) — администраторам: заявка не должна лечь молча.
     */
    /** Управляющие парковки города — тем, кто ведёт выдачу (`SyncParkRelease`: сменился получатель по сделке). */
    public function parkManagersOf(?int $city)
    {
        return $this->parkManagers($city);
    }

    private function parkManagers(?int $city = null)
    {
        $staff = $this->parkStaff($city);
        $managers = $staff->filter->isParking()->values();

        return $managers->isNotEmpty() ? $managers : $staff->filter->isParkAdmin()->values();
    }

    private function parkStaff(?int $city = null)
    {
        return User::parkStaff()->whereNotNull('approved_at')->get()->filter(fn (User $u) => ! $city || ! ($own = City::of($u)) || $own === $city)->values();
    }

    /** Ход наш на оплате без счёта: сотрудникам и владельцу — что нужно (выставить, вписать долю, назначить вознаграждение). */
    public function invoiceNeeded(Deal $deal, ?string $gap): void
    {
        $deal->loadMissing(['buyer', 'offer']);
        Notification::send(self::dealStaff(), (new InvoiceNeededNotice($deal, $gap))->withTelegram(new InvoiceNeededMessage($deal, $gap)));
    }

    /** Сторона площадки: подтверждения, интерес, оценки, люди, деньги вне сделок — админам. */
    private function staff()
    {
        return User::withRole(Role::Admin)->get();
    }

    /** Деньги сделки и гаража — тем, кто ведёт сделки; счёт без них — админам. */
    private function moneyStaff(Invoice $invoice)
    {
        return $invoice->deal_id || GarageCar::ofInvoice($invoice) ? self::dealStaff() : $this->staff();
    }
}
