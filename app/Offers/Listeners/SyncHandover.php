<?php

namespace App\Offers\Listeners;

use App\Chats\StepAsk;
use App\Logistics\Actions\SelfPickup;
use App\Logistics\Events\TransportAssigned;
use App\Logistics\Events\TransportMoved;
use App\Logistics\Events\TransportRequested;
use App\Logistics\Point;
use App\Notifications\YourTurnNotice;
use App\Offers\Actions\MarkContractSigned;
use App\Offers\CarPlace;
use App\Offers\Deal;
use App\Offers\Handover;
use App\Offers\Offer;
use App\Users\User;
use App\Workflow\Actions\PlaceOnStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Events\StageEntered;
use App\Workflow\Outcome;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Шаг получения продажи («Забрать автомобиль» → «Автомобиль забрал», у гаража «Автомобиль передан») и вывоз в
 * логистике — одно событие (17.10.2026: вывоз — задача логистики, а не маршрут). Шаг проходит сам:
 * — менеджер сделки сам вывозит и нажал в логистике «Забрал» — машина у него;
 * — вывоз привёз машину в гараж менеджера сделки («Привёз» с точкой `keeper`);
 * — продажа пришла на шаг получения, а машина уже у него.
 * Шаг связи перед получением (Т-Страхование «Связаться с владельцем», `Stage::contactExit`) — так же: машина у него или у нас —
 * пропуском до шага получения, везёт логистика — ход наш (18.11.2026).
 * Обратно: менеджер нажал в сделке «Автомобиль забрал» — задача вывоза закрывается «у него» (`SelfPickup`; вёл логист — отменена).
 * Конец пути гаражной ставит машину на «Подготовку» (`CloseGarageDeal`, `StartPrepOnArrival`).
 * Чей ход на шаге получения — того, кто везёт (`turn`, 17.10.2026, прогон этапов): везёт логистика — ход наш, без часов и
 * просьбы менеджеру; вывоз отменили или привезли к нам — снова его «Заберите автомобиль».
 */
final class SyncHandover
{
    public function __construct(private TakeExit $take, private SelfPickup $self, private PlaceOnStage $place) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            TransportMoved::class => 'moved',
            TransportAssigned::class => 'assigned',
            TransportRequested::class => 'assigned',
            StageEntered::class => 'entered',
        ];
    }

    public function moved(TransportMoved $e): void
    {
        $t = $e->transport;
        $offer = $t->saleOffer();
        $deal = $offer?->deal()->first();
        if (! $deal?->isActive()) {
            return;
        }
        $deal->setRelation('offer', $offer);
        $own = $deal->buyer_id !== null && $t->executor_id === $deal->buyer_id;
        $handed = $e->step === 'delivered' && $t->destination === Point::Keeper && $offer->keeper()?->id === $deal->buyer_id;
        if (($e->step === 'picked' && $own) || $handed) {
            $this->pressSale($deal, $e->by ?? $this->system());
        }
        // Привезли к нам, а продажа ждёт получения — шаг проходит сам (15.11.2026).
        if ($e->step === 'delivered' && ! $handed && $this->passIfWithUs($deal->fresh()->setRelation('offer', $offer->fresh()), $e->by ?? $this->system())) {
            return;
        }
        $this->turn($offer->fresh());
    }

    /** Назначили, сняли или попросили вывоз — ход на шаге получения за тем, кто везёт. */
    public function assigned(TransportAssigned|TransportRequested $e): void
    {
        if ($offer = $e->transport->saleOffer()) {
            $this->turn($offer);
        }
    }

    /** Продажа пришла на шаг получения, а машина уже у менеджера сделки. */
    public function entered(StageEntered $e): void
    {
        if ($e->track !== Track::Sale) {
            return;
        }
        $offer = $e->offer;
        $deal = $e->deal ?? $offer->deal()->first();
        // «Автомобиль забрал» в сделке — машина у менеджера: вывоз в логистике закрыт, ему туда ходить не нужно.
        if ($e->exit && $e->exit->actor === Actor::Manager && Handover::picked($e->exit) && $deal?->buyer) {
            ($this->self)($offer, $deal->buyer, $e->by ?? $this->system());

            return;
        }
        // Сделка через поставщика (30.11.2026): забрал покупатель — машина у покупателя, наш вывоз (если ещё открыт) не нужен.
        if ($e->exit && $deal?->viaSupplier() && ! $deal->buyer_id && $e->exit->from?->handsStep() && ! $e->back) {
            if (($t = \App\Logistics\Transport::openFor($offer)) && $t->isPickup() && ! $t->state->picked()) {
                app(\App\Logistics\Actions\AuctionPickup::class)($offer, $e->by ?? $this->system(), now());
            }
            app(\App\Workflow\Actions\SetCarPlace::class)($offer->fresh(), \App\Offers\CarPlace::Buyer, $e->by ?? $this->system());

            return;
        }
        // Откатили сделку на шаг получения (30.11.2026, Лада 799234/2026: «Автомобиль забрал» тут же нажимался снова — машина
        // «у менеджера» по прошлому нажатию): шаг сам не проходим, а вывоз «сам», закрытый тем нажатием, — тоже назад.
        if ($e->back) {
            if ($deal?->isActive() && $e->to->handsStep()) {
                $this->undone($offer, $e->by ?? $this->system());
                $this->turn($offer->fresh(), $deal->fresh());
            }

            return;
        }
        if (! $deal?->isActive() || $offer->car_place !== CarPlace::Keeper || $offer->standsWith()?->id !== $deal->buyer_id) {
            // Машина у нас (парковка, «Стоит у нас») — шаг получения проходит сам (15.11.2026, владелец).
            if ($deal && $e->to->handsStep() && $this->passIfWithUs($deal->setRelation('offer', $offer), $e->by ?? $this->system())) {
                return;
            }
            if ($deal && $e->to->handsStep()) {
                $this->turn($offer, $deal);
            }

            return;
        }
        $this->pressSale($deal->setRelation('offer', $offer), $e->by ?? $this->system());
    }

    /** Вывоз «сам», уже забранный, — откатить «Забрал» без нового отката сделки (`Logistics\Actions\StepBack`, `sale: false`). */
    private function undone(Offer $offer, User $by): void
    {
        $t = $offer->unsetRelation('pickupTask')->pickup();
        if ($t && $t->channel === \App\Logistics\Channel::Manager && $t->state->picked() && $t->isPickup()) {
            app(\App\Logistics\Actions\StepBack::class)($t, $by, sale: false);
        }
    }

    /**
     * Шаг «Забрать автомобиль» ждёт того, кто везёт: открытый вывоз не у менеджера (логист, наши, другой менеджер,
     * ещё никто — вывоз заказан) — ход наш, часов и просьбы «Заберите автомобиль» у менеджера нет (Совкомбанк с логистом:
     * он видел «Заберите» и копил просрочку за чужую дорогу). Вывоза нет, он у менеджера или закрыт — ход его, часы от сейчас.
     */
    private function turn(Offer $offer, ?Deal $deal = null): void
    {
        $deal ??= $offer->deal()->first();
        $position = $offer->unsetRelation('positions')->position(Track::Sale);
        if (! $deal?->isActive() || ! $position?->stage->handsStep()) {
            return;
        }
        // Ход наш и тогда, когда забирает сам менеджер, а контакта ему не показали (04.12.2026, `PassTurnOnContact`).
        $ours = $deal->setRelation('offer', $offer->unsetRelation('pickupTask'))->carried() || $deal->awaitsContact($position->stage);
        if ($ours && $position->waits_for !== WaitsFor::Us) {
            $position->update(['waits_for' => WaitsFor::Us, 'deadline_at' => null, 'reminded_at' => null, 'overdue_at' => null]);
            Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->get()->each->delete();
        } elseif (! $ours && $position->waits_for === WaitsFor::Us) {
            $position->update(['waits_for' => null, 'deadline_at' => $position->stage->deadlineFor($offer, Carbon::now()), 'reminded_at' => null, 'overdue_at' => null]);
            $open = Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->exists();
            // Ход вернулся к нему (выбрали «Забирает менеджер» после входа в шаг, логистику сняли, привезли к нам) — «Ваш ход».
            // После коммита: событие идёт из транзакции «Принять» или назначения, а уведомление — в очереди (`after_commit`
            // выключен) — работник мог взять его раньше и не найти просьбы.
            if (! $open && $deal->buyer && $position->stage->awaitsManager($deal)) {
                $requirement = Requirement::askFor($deal, $position->stage, $position);
                $buyer = $deal->buyer;
                DB::afterCommit(fn () => $buyer->notify(new YourTurnNotice($requirement->load('offer'))));
                StepAsk::post($requirement);
            }
        }
    }

    /** Выдали с нашей парковки менеджеру сделки (13.11.2026, `SyncOffer::released`): вывоза нет — шаг получения проходит так. */
    public function handedFromPark(Deal $deal, User $by): void
    {
        // Раньше «Подписания» — на подготовке договора, выборе времени, записи — тоже (28.12.2026: из десяти таких выдач сдвинулась одна).
        if (MarkContractSigned::byRelease($deal)) {
            return;
        }
        $offer = $deal->offer->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage;
        // Альфа: машину выдают у нас только после подписания ДКП (13.11.2026, X6 № 2610041185 — «ТС передаётся покупателю при
        // предъявлении паспорта» после договора). Шаг «Подписание» ещё ждёт «Договор подписан» — выдача и есть его конец.
        $signed = $stage?->exitsFor(Actor::Staff, $deal)->first(fn ($x) => mb_strtolower(trim($x->label)) === 'договор подписан за менеджера');
        if ($signed) {
            ($this->take)($offer, $signed, Actor::Staff, $by);

            return;
        }
        $this->pressSale($deal, $by);
    }

    /**
     * Машина у нас, а продажа на шаге получения (15.11.2026, владелец: «почему горит, что менеджер должен забрать автомобиль,
     * если мы его уже вывезли», 2610131943 — выбрал «шаг проходит сам»): продажа идёт дальше тем же путём, что «Автомобиль
     * передан», но без исхода — «Менеджер забрал автомобиль» было бы неправдой и закрыло бы вывоз «у него». Просьба «Заберите
     * автомобиль» закрывается. Не трогаем, где переход закрывает сделку (своя машина — ждёт выдачи с парковки) и параллельную.
     */
    public function passIfWithUs(Deal $deal, User $by): bool
    {
        $offer = $deal->offer->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage;
        if (! $deal->isActive() || ! $stage?->handsStep() || ! $deal->carWithUs()) {
            return false;
        }
        // Шаг связи перед получением — пропуском до шага получения; вход в него (`entered`) проходит и его.
        if ($this->skipContact($deal, $stage, $by, 'автомобиль у нас')) {
            return true;
        }
        $exit = $stage->exitsFor(Actor::Staff, $deal)->first(fn ($x) => self::handsOver($x))
            ?? $stage->exitsFor(Actor::Manager, $deal)->first(fn ($x) => Handover::picked($x));
        if (! $exit?->to || Deal::closes($exit)) {
            return false;
        }
        Requirement::closeOpen($deal, $stage->id, ['closed_by' => 'system', 'exit' => 'Автомобиль у нас']);
        ($this->place)($offer, $exit->to, $by, payload: ['label' => '«'.$stage->name.'» пройден: автомобиль у нас']);

        return true;
    }

    private function pressSale(Deal $deal, User $by): void
    {
        /** @var Offer $offer */
        $offer = $deal->offer->unsetRelation('positions');
        $stage = $offer->position(Track::Sale)?->stage;
        // Шаг связи перед получением (Т-Страхование) — сначала пропуском до получения; вход в него мог уже пройти и его.
        if ($stage && $this->skipContact($deal, $stage, $by, 'автомобиль у менеджера')) {
            $stage = $offer->unsetRelation('positions')->position(Track::Sale)?->stage;
            if (! $stage?->isPickupStep()) {
                return;
            }
        }
        // Шаг его — «Автомобиль забрал»; отдавали мы (гараж, везём ему сами) — «Автомобиль передан».
        $exit = $stage?->exitsFor(Actor::Manager, $deal)->first(fn ($x) => Handover::picked($x))
            ?? $stage?->exitsFor(Actor::Staff, $deal)->first(fn ($x) => self::handsOver($x));
        if ($exit) {
            ($this->take)($offer, $exit, $exit->actor, $by);
        }
    }

    /**
     * Шаг связи перед получением (Т-Страхование «Связаться с владельцем», 18.11.2026), а машина уже у менеджера или у нас — шаг
     * проходит без исхода: «Связался с владельцем» было бы неправдой. Просьба закрывается, продажа — на шаг получения.
     */
    private function skipContact(Deal $deal, Stage $stage, User $by, string $why): bool
    {
        $exit = $stage->contactExit();
        if (! $exit?->to) {
            return false;
        }
        Requirement::closeOpen($deal, $stage->id, ['closed_by' => 'system', 'exit' => mb_ucfirst($why)]);
        ($this->place)($deal->offer->unsetRelation('positions'), $exit->to, $by, payload: ['label' => '«'.$stage->name.'» пройден: '.$why]);

        return true;
    }

    /** Исход шага передачи: менеджер забрал или мы передали. */
    private static function handsOver(Outcome $exit): bool
    {
        return ($exit->actor === Actor::Manager && Handover::picked($exit))
            || ($exit->actor === Actor::Staff && mb_strtolower(trim($exit->label)) === 'автомобиль передан');
    }

    private function system(): User
    {
        return \App\Billing\Robot::user();
    }
}
