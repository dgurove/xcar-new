<?php

namespace App\Offers\Actions;

use App\Billing\FeeGate;
use App\Garage\Actions\ReserveCar;
use App\Garage\Car;
use App\Garage\Events\GarageChanged;
use App\Logistics\Listeners\NotifyLogistics;
use App\Logistics\Transport;
use App\Logistics\TransportNotice;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\BidState;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Events\BidAccepted;
use App\Offers\Events\BidDeclined;
use App\Offers\Giving;
use App\Offers\Offer;
use App\Offers\OfferEvent;
use App\Offers\OfferEventType;
use App\Offers\OfferNumber;
use App\Offers\OfferState;
use App\Offers\Selling;
use App\Offers\SupplierLetters;
use App\Offers\Parallels;
use App\Offers\VendorInterest;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actor;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * «Отдать» (18.10.2026, владелец: «договорились с Романом, что машина ему по такой-то цене, — а приходится публиковать
 * только ему и подтверждать за него») — одна дверь в сделку и в гараж: из черновика (в гараж — и без цены продажи), из
 * продажи и из сделки (отдать другому). Принять подтверждение — то же самое с готовым подтверждением.
 *
 * Сделка всегда стоит на подтверждении: нет его — заводится от имени сотрудника (`PlaceBid::record`, `placed_by`), так
 * история, страница предложения у менеджера на сайте, резерв и отмена работают одинаково. Исключение одно — гараж без
 * менеджера («взяли под себя», платим мы). Остальные подтверждения не отклоняются — это резерв: выбранный передумал, и
 * машину отдают другому тем же действием; прежняя сделка тогда отменяется, этап остаётся, его просьба — новому.
 *
 * Деньги фиксируются тут же: закупочная — какой её видел менеджер, подтверждая (`bids.cost`, закреплена навсегда),
 * вознаграждение и режим — менеджер их не увидит до счёта. Схема оплаты (`DealScheme`): ДКП и «страховой напрямую» —
 * сколько покупатель отдаёт не нам, вознаграждение он удерживает сам; гаражная «платит менеджер» — наша доля по ссылке.
 * Счета — после согласования с поставщиком (`AgreeDeal` из `EnterStage`), без маршрута — сразу.
 *
 * Гаражная — сделка без цены и вознаграждения, но с тем, кто платит поставщику: машина сразу в гараже «Ждёт машину»
 * (`ReserveCar`), привезёт её вывоз. Маршрут — с входа сделки (`Workflow::dealEntry`): у открытого — исходом приёма, у
 * черновика — прямо туда; черновик получает настоящий номер, как при публикации.
 */
final class Give
{
    public function __construct(private ChangeOfferState $changeState, private CancelDeal $cancelDeal, private EnterStage $enter,
        private ReserveCar $reserve, private AgreeDeal $agree, private AssignDealPickup $pickup) {}

    public function __invoke(Giving $g, User $by): Deal
    {
        return DB::transaction(function () use ($g, $by) {
            $offer = Offer::whereKey($g->offer->id)->lockForUpdate()->firstOrFail();
            // Из гаража — только через «Передать… → В сделку» (`GarageToDeal`): он сначала снимает строку гаража (19.11.2026).
            $fromGarage = $offer->state === OfferState::Garage && ! Car::where('offer_id', $offer->id)->exists();
            if (! $fromGarage && ! in_array($offer->state, [OfferState::Draft, OfferState::Gallery, OfferState::Open, OfferState::Sold], true)) {
                throw ValidationException::withMessages(['give' => 'Отдать можно из черновика, продажи или сделки']);
            }
            $bid = $g->bid ? $this->activeBid($g->bid, $offer) : null;
            if (! $bid) {
                Selling::assertGives($by, $offer);
            }
            // «Себе» (08.12.2026, `Bid::isOurs`): `user_id` — кто внёс, держателя нет — «Взяли под себя» или сделка «Себе» (`via = own`).
            $manager = $bid ? ($bid->isOurs() ? null : $bid->user) : $g->manager;
            $garage = $bid ? $bid->isGarage() : $g->garage;
            $this->check($offer, $manager, $garage, $bid ? $bid->amount : $g->amount, $bid !== null);
            $this->checkBuyer($offer, $manager, $garage, $g->buyerPrice ?? $g->cost ?? $bid?->frozenCost() ?? $offer->floor_price);

            $bid ??= $manager ? PlaceBid::record($offer, $manager, $by, $garage ? null : $g->amount, null, $garage ? BidKind::Garage : BidKind::Buyer) : null;
            // Закупочная менеджера — какой она была, когда он подтверждал (15.10.2026), или вписанная админом при принятии
            // (28.10.2026); нынешняя, если другая, — закупочная поставщика, только админу.
            $cost = $g->cost ?? $bid?->frozenCost() ?? $offer->floor_price;
            // Не выше закупочной — только с согласия (14.10.2026: сделка 3308 ушла в минус молча). Закупочную могли поднять
            // после того, как открыли шторку, — тогда переспрашиваем.
            // Форма сама переспрашивает «в минус?» и шлёт согласие (`commission_controller`); сюда доходит, только если закупочную
            // подняли, пока шторка была открыта, — нажать ещё раз, форма спросит уже с новой.
            if (! $garage && ! $g->loss && $cost && $bid->amount <= $cost) {
                $under = $cost - $bid->amount;
                throw ValidationException::withMessages(['give' => ($under > 0 ? 'Сумма на '.Money::rub($under).' ниже закупочной ' : 'Без наценки, закупочная ').Money::rub($cost).': если всё верно, отдать ещё раз']);
            }

            if ($g->parallel) {
                return $this->parallel($offer, $g, $bid, $manager, $cost, $by);
            }
            // «Не снимать с продажи»: как машину показывают сейчас — запомнить до перехода в сделку (он гасит «Срочно» и публикацию).
            $show = $g->keepUntil ? PublishDeal::saleShow($offer) : null;

            // Отдаём другому: прежняя сделка отменяется, прежний победитель узнаёт об этом.
            $previous = $offer->deal()->with('bid')->first();
            $same = false;
            if ($previous) {
                // Гаражную тому же менеджеру (с 03.12.2026 условия гаражной меняет `HandOverGarage`, сюда — пересдача из
                // «Отдать»): его вывоз и место в гараже остаются — машину не отбирают (было: вывоз отменился «Сделка отменена»).
                $same = $previous->isGarage() && $garage && $manager && $previous->buyer_id === $manager->id;
                // Вывоз нашей логистикой (не «забирает сам» прежнего менеджера) машине нужен и при новой сделке — не отменяется
                // (25.11.2026: переприём отменял вывоз с назначенным водителем, `tellPickupWorkers` ниже его уже не находил).
                $trip = Transport::openFor($offer);
                $keepTrip = $same || ($trip && ! $trip->isSelfPickup());
                $keepBid = $g->keepPrevious && self::keepsPrevious($previous, $manager);
                ($this->cancelDeal)($previous, $by, keepCar: $same, keepBid: $keepBid, keepPickup: $keepTrip, same: $same);
                if ($keepBid) {
                    $offer->log(OfferEventType::BidDeclined, $by, ['bid_id' => $previous->bid_id, 'reserve' => true, 'amount' => $previous->bid->amount, 'manager' => $previous->buyer->name]);
                }
                if ($previous->bid) {
                    BidDeclined::dispatch($previous->bid->refresh(), $by);
                }
                $offer->unsetRelation('deal');
                // Публиковали для других поверх прежней сделки (`PublishDeal`) — выбрали, кому отдать: публикация снята
                // (не снимаем с продажи — остаётся, `keep` ниже ставит новый срок).
                if (! $show) {
                    app(PublishDeal::class)->stop($offer, $by, 'Отдали другому менеджеру, публикация для других снята');
                }
            }
            $bid?->update(['state' => BidState::Accepted, 'decided_at' => now(), 'decided_by' => $by->id]);
            // Интерес поставщику без сделки с его ответом (`VendorInterest`) — до смены состояния: метки снимает `Offer::saving`.
            $ready = VendorInterest::readyOf($offer);

            $deal = $this->deal($offer, $g, $bid, $manager, $garage, $cost);
            // Переприём (25–26.11.2026): что про машину и поставщика, а тому же менеджеру и про покупателя, — новой сделке (`CarryDeal`).
            // Прежнюю только что отменили («Менеджер отказался», приняли резерв) — та же продажа, берём у неё.
            $prior = $previous ?? CarryDeal::prior($offer);
            $carried = $prior && app(CarryDeal::class)($prior, $deal);
            // «Изменить гараж» тому же менеджеру — его строка гаража с расходами переходит к новой сделке (25.11.2026: `ReserveCar` сносил
            // ждущую строку, расходы уходили каскадом; уже у менеджера — встала бы вторая строка).
            $kept = $same ? Car::where('offer_id', $offer->id)->where('deal_id', $previous->id)->first() : null;
            // «Отдаём за»: пустое поле уже названную тому же держателю не стирает (29.12.2026), как в «Передать…».
            $buyerPrice = $garage && $manager?->holdsAsBuyer() ? $g->buyerPrice ?? $kept?->buyer_price : null;
            $offer->log(OfferEventType::BidAccepted, $by, array_filter(['bid_id' => $bid?->id, 'amount' => $deal->amount, 'commission' => $deal->commission,
                'garage' => $deal->garage_payer?->value, 'later' => $deal->buyer_later ?: null, 'manager' => $bid ? null : $manager?->id,
                'scheme' => $deal->scheme->value, 'dkp' => $deal->ownerPrice(), 'share' => $deal->share,
                'cost' => $g->cost !== null && $bid && $g->cost !== $bid->frozenCost() ? [$bid->frozenCost(), $g->cost] : null,
                'buyer_price' => $buyerPrice,
                'holder_buyer' => ($garage && $manager?->holdsAsBuyer()) ?: null], fn ($v) => $v !== null));
            $this->carPrice($deal, $g, $by);
            $deal->setRelation('offer', $offer);
            // Покупатель по договору у супер-покупателя — он сам, выбирать некого; вознаграждения у его сделки нет — его
            // снимает сама сделка (`Deal::booted`).
            if ($deal->isDirect()) {
                DealContract::for($deal);
            }
            if ($kept) {
                $kept->update(['deal_id' => $deal->id, 'buyer_price' => $buyerPrice]);
                GarageChanged::dispatch($kept);
            } elseif ($garage) {
                ($this->reserve)($deal, $by, $buyerPrice);
            }

            $offer = $previous && $offer->state === OfferState::Sold ? $this->handOver($offer, $previous, $deal, $by) : $this->enterDeal($offer, $deal, $by);
            // Перенесли ответы поставщика или доп. просьбы — окну и счётчикам перечитаться.
            $carried && Disclose::publish($deal->setRelation('offer', $offer));
            $offer->unsetRelation('positions');
            // Поставщик уже ответил на наш интерес — «Письмо о покупке» засчитано, «Поставщик согласовал» проходит сам.
            VendorInterest::intoDeal($offer, $ready);
            if (! $offer->position(Track::Sale)) {
                // Маршрута нет — согласовывать не с кем и ждать со страховой нечего: счета сразу, гаражная — сразу «В гараже».
                ($this->agree)($deal->fresh(), $by);
                // Подбор не оплачен — ждёт его в «Идёт сделка», оплатили — в гараж сама (`Billing\FeeGate::release`).
                if ($garage && ! FeeGate::holds($deal)) {
                    ($this->changeState)($offer->fresh(), OfferState::Garage, $by);
                }
            }
            if ($g->pickup) {
                ($this->pickup)($offer, $deal->fresh(), $g->pickup, $by, $g->where, $previous, $g->arrivedAt);
            }
            // ТС у нас на стоянке (13.11.2026): получение — выдачей; гаражной без маршрута `EnterStage` её не заведёт — заводим тут.
            if ($deal->isGarage() && $offer->fresh('parkVehicle')->onPark()) {
                app(SyncParkRelease::class)($deal->fresh(['offer']), $by);
            }
            // Вывоз уже у логиста или водителя — им кому и куда теперь везти (10.11.2026); «Менеджер сам» говорит смена исполнителя.
            self::tellPickupWorkers($offer, $deal, $by);
            // Покупателю с гаражом у Совкомбанка счёт на его цену — сразу (`SyncDealInvoices`): ждать «да» там нечего.
            if ($garage && $manager?->holdsAsBuyer() && $deal->isCommission()) {
                app(SyncDealInvoices::class)($deal->fresh(), $by);
            }
            // Вопрос о выросшей закупочной по этому подтверждению — теперь вопрос сделки (28.10.2026): иначе он гас молча, и
            // сделка вставала по прежней закупочной. Вписал закупочную сам админ — спрашивать уже не о чем.
            if ($bid) {
                app(ApplyReprice::class)->carryToDeal($bid, $deal->fresh(), $by, $g->cost !== null);
                BidAccepted::dispatch($bid, $by);
            }
            // Совкомбанк (по комиссии): согласовывать с поставщиком нечего — покупатель дело менеджера сразу с принятия, как у Альфы
            // с «Беру в работу» (14.11.2026, владелец: «у Совкома не сделали, срочно»; `Deal::buyerOpen`).
            if ($deal->isCommission()) {
                app(AskBuyer::class)->ask($deal);
            }
            if ($show) {
                app(PublishDeal::class)->keep($offer->fresh(['deal', 'vendor']), $show, $g->keepUntil, $by);
            }
            // ДКП ПРАЙМ «за счёт собственника» (14.11.2026): комитент — сам из договора комиссии в письмах, после записи сделки.
            DB::afterCommit(fn () => app(FillCommissionOwner::class)($deal->fresh(['offer.vendor', 'contract'])));
            // Продавец ДКП собственника — из паспорта в письмах страховой (25.11.2026, `FillOwnerFromPassport`).
            DB::afterCommit(fn () => app(FillOwnerFromPassport::class)($deal->fresh(['offer.vendor', 'contract'])));
            // Менеджер в подтверждении попросил доп. запрос (27.11.2026, `ExtraWant`, `bids.extra_picks`) — сделка сразу с его просьбой.
            // Сбой просьбы не роняет принятие: сделка уже записана, просьбу тогда заводят руками.
            DB::afterCommit(fn () => rescue(fn () => app(WantExtra::class)->fromBid($deal->fresh(['offer', 'buyer']))));

            return $deal;
        });
    }

    /**
     * Встанет ли подтверждение прежнего менеджера в резерв, когда сделку отдают другому (28.12.2026, Camry 2612256050: принятое
     * молча стало «отклонено», хотя остальные подтверждения при принятии ждут резервом). Нет — у гаражной, «Себе», у того же
     * менеджера и когда у него уже есть живое подтверждение (`bids_one_active`). Шторка спрашивает по нему же (`x-offer.give-previous`).
     */
    public static function keepsPrevious(Deal $previous, ?User $to = null): bool
    {
        return ! $previous->isGarage() && $previous->buyer_id && $previous->buyer_id !== $to?->id
            && $previous->bid?->state === BidState::Accepted && ! $previous->bid->isOurs()
            && ! Bid::where('offer_id', $previous->offer_id)->where('user_id', $previous->bid->user_id)->where('state', BidState::Active)->where('ours', false)->exists();
    }

    /**
     * Отдали менеджеру, а вывоз уже в работе у логиста или водителя (10.11.2026, админ: «информировать исполнителя, что ушла в
     * гараж и какому менеджеру», «и не только в гараж»): им — `TransportNotice::given` после записи. Везёт сам менеджер — нет:
     * прежним водителю и логисту «Вывоз не нужен» шлёт смена исполнителя (`NotifyLogistics::assigned`).
     */
    private static function tellPickupWorkers(Offer $offer, Deal $deal, User $by): void
    {
        $t = Transport::openFor($offer->fresh());
        if (! $t || $t->isSelfPickup()) {
            return;
        }
        $t->load(['executor', 'logist']);
        $workers = NotifyLogistics::workers($t, $by);
        if ($workers->isNotEmpty()) {
            $deal = $deal->fresh('buyer');
            DB::afterCommit(fn () => Notification::send($workers, TransportNotice::given($t->fresh(), $deal)));
        }
    }

    private function activeBid(Bid $bid, Offer $offer): Bid
    {
        $bid = Bid::whereKey($bid->id)->lockForUpdate()->firstOrFail();
        if ($bid->state !== BidState::Active || $bid->offer_id !== $offer->id) {
            throw ValidationException::withMessages(['give' => 'Подтверждение уже '.mb_strtolower($bid->state->label())]);
        }
        $bid->setRelation('offer', $offer);

        return $bid;
    }

    /** Кому и за сколько можно отдать. Готовое подтверждение уже прошло свои проверки — его не переспрашиваем. */
    private function check(Offer $offer, ?User $manager, bool $garage, ?int $amount, bool $hasBid): void
    {
        if ($hasBid) {
            return;
        }
        if ($garage) {
            if ($manager && ! $manager->isManager() && ! $manager->garageBuyer()) {
                throw ValidationException::withMessages(['manager_id' => 'В гараж ТС берёт менеджер или покупатель с гаражом']);
            }

            return;
        }
        $errors = array_filter([
            'manager_id' => ! $manager ? 'Кому отдать' : (! $manager->canBid() ? 'В сделку отдают менеджеру' : null),
            // Цены продажи сделке не нужно — у неё своя цена и закупочная (12.11.2026, начальник: черновик «Без продажной цены»
            // отдать в сделку было нельзя). Нет ни закупочной, ни цены продажи — нечего зафиксировать в сделке.
            'give' => ! $offer->floor_price && ! $offer->asking_price ? 'Сначала закупочная' : null,
            'amount' => ! $amount || $amount < 1 ? 'Цена подтверждения' : null,
        ]);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Покупателю в гараж (20.10.2026): только где поставщику платим мы — и супер-покупателю, что сам нажал «В гараж». Цена
     * («Отдаём за») не обязательна (29.12.2026, владелец: «зачастую неизвестна, пока не нашли покупателя»): назовут потом (`SetBuyerPrice`).
     * `$floor` — она или закупочная: ни того ни другого — предела цены у держателя не было бы вовсе (`Car::holderFloor`).
     */
    private function checkBuyer(Offer $offer, ?User $holder, bool $garage, ?int $floor): void
    {
        if (! $garage || ! $holder?->holdsAsBuyer()) {
            return;
        }
        if (! $holder->garageBuyer()) {
            throw ValidationException::withMessages(['manager_id' => 'Гараж покупателю не включён']);
        }
        if (! $offer->garageToBuyer()) {
            throw ValidationException::withMessages(['give' => 'У этого поставщика покупателю в гараж не отдать: платить поставщику некому']);
        }
        if (! $floor) {
            throw ValidationException::withMessages(['buyer_price' => 'Закупочной нет, нужно «Отдаём за»']);
        }
    }

    /**
     * Счёт за ТС ПРАЙМ / Р.О.С., вписанный шкалой «в счёт | ссылкой» шторки (18.12.2026, `x-deal.invoice-split` в `x-offer.give-deal`):
     * в договор сделки, равное умолчанию — пустым; проверка — `Deal::carPriceFor`, как в окне денег. Не трогали — не пишется.
     */
    private function carPrice(Deal $deal, Giving $g, User $by): void
    {
        if ($g->carPrice === null || $deal->isGarage() || ! $deal->schemeOf()->paysCar() || $deal->amount === null) {
            return;
        }
        $car = Deal::carPriceFor($deal->schemeOf(), (int) $deal->cost, $deal->carCap(), $g->carPrice);
        if ($car === null) {
            return;
        }
        DealContract::for($deal)->update(['car_price' => $car]);
        $link = (int) $deal->linkDue();
        $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Счёт '.$deal->schemeOf()->short().' '.Money::rub($car).', подбор '.($link > 0 ? 'ссылкой '.Money::rub($link) : 'в счёте')]);
    }

    private function deal(Offer $offer, Giving $g, ?Bid $bid, ?User $manager, bool $garage, ?int $cost, bool $parallel = false): Deal
    {
        $scheme = DealScheme::resolve($offer, $g->scheme);
        [$commission, $payer, $share, $later] = [$g->commission, null, null, false];
        // Не вписали — доля менеджера от разницы, если она у него задана (13.11.2026, `users.deal_share`, `Deal::shareOf`).
        if ($commission === null && $manager?->deal_share !== null && $bid?->amount !== null && $cost !== null && ! $manager->isSuperBuyer()) {
            $commission = Deal::shareOf($bid->amount - $cost, $manager->deal_share);
        }
        // «Себе» для покупателя (08.12.2026, `Deal::ownBuyer`): менеджера нет — и вознаграждения нет, вся разница наша.
        $own = $bid?->isOurs() && ! $garage;
        if ($own) {
            [$commission, $share] = [0, 0];
        }
        if ($garage) {
            // Без менеджера — «взяли под себя» и покупателю с гаражом — мы (расчёта у него нет, он платит свою цену счётом ПРАЙМ,
            // 20.10.2026). Совкомбанк — платит менеджер (ПРАЙМ по счёту). Остальным менеджерам, и Т-Страхованию тоже, — покупатель,
            // которого назовут потом (`Deal::buyerLater`).
            // Плательщик — правилом, без выбора (03.12.2026, `Offer::garagePayerFor`): менеджеру — покупатель потом, доли нет.
            [$payer, $later] = $offer->garagePayerFor($manager);
            $commission = null;
        }
        // С машиной в памяти: новая идущая ставит указатель и у этого `$offer` (`Deal::saved`), а не только в базе.
        $deal = new Deal(['offer_id' => $offer->id, 'bid_id' => $bid?->id, 'buyer_id' => $manager?->id, 'amount' => $bid?->amount, 'parallel' => $parallel, 'via' => $own ? 'own' : null,
            'cost' => $cost, 'supplier_cost' => $offer->floor_price && $offer->floor_price !== $cost ? $offer->floor_price : null,
            'owner_price' => $scheme->paysSelection() && ! $garage ? ($g->ownerPrice ?? $offer->owner_price ?? $cost) : null,
            'share' => $share, 'commission' => $commission, 'scheme' => $scheme, 'garage_payer' => $payer, 'buyer_later' => $later]);
        $deal->setRelation('offer', $offer)->save();

        return $deal;
    }

    /**
     * «Поручить параллельно» (07.11.2026, начальник: «чтобы Прадо был не только у Тужикова, но и у Зайцева, и они не видели
     * друг друга»): идущая сделка остаётся как есть, этому менеджеру — параллельная на тех же деньгах, что «Передать
     * полностью» (схема, вознаграждение, закупочная), со своим теневым шагом (`Parallels`). Ему — обычное «Подтверждение
     * принято», главному — ничего. Только сделке покупателя и пока по главной не платили (`Parallels::locked`).
     */
    private function parallel(Offer $offer, Giving $g, ?Bid $bid, ?User $manager, ?int $cost, User $by): Deal
    {
        $main = $offer->deal()->first();
        $error = match (true) {
            ! $bid => 'Параллельно поручают подтверждению из резерва',
            ! $main || $offer->state !== OfferState::Sold => 'Параллельно поручают, только когда ТС уже в сделке',
            $bid->isGarage() => 'В гараж параллельно не поручить',
            $main->buyer_id === $manager?->id => 'Сделка и так у этого менеджера',
            Deal::where('offer_id', $offer->id)->where('buyer_id', $manager?->id)->parallel()->exists() => 'Ему уже поручено параллельно',
            default => Parallels::locked($main),
        };
        if ($error) {
            throw ValidationException::withMessages(['give' => $error]);
        }
        $bid->update(['state' => BidState::Accepted, 'decided_at' => now(), 'decided_by' => $by->id]);
        $deal = $this->deal($offer, $g, $bid, $manager, false, $cost, parallel: true);
        $deal->setRelation('offer', $offer);
        if ($deal->isDirect()) {
            DealContract::for($deal);
        }
        $stage = $offer->unsetRelation('positions')->position(Track::Sale)?->stage;
        $to = $stage ? Parallels::target($deal, null, $stage)?->loadMissing('block') : null;
        // Одна строка «Истории» — она же первый шаг его пути (`Path::journal` берёт и её).
        $offer->log(OfferEventType::Parallel, $by, ['do' => 'given', 'deal' => $deal->id, 'manager' => $manager?->id, 'bid_id' => $bid->id,
            'amount' => $deal->amount, 'main' => $main->id, 'scheme' => $deal->scheme->value, 'commission' => $deal->commission,
            'track' => Track::Sale->value, 'to' => $to?->name, 'to_id' => $to?->id, 'block' => $to?->block?->name]);
        if ($to) {
            Parallels::enter($deal, $to, $by, log: false);
        }
        BidAccepted::dispatch($bid, $by);

        return $deal->fresh();
    }

    /**
     * Отдали другому: этап тот же, просьба к менеджеру — новому (вход на этап заводит её по сделке). Сменилась ветка (гараж
     * «платим мы» ↔ остальные) — с начала сделки: этап чужой ветки этой сделке не подходит.
     */
    public function handOver(Offer $offer, Deal $previous, Deal $deal, User $by): Offer
    {
        $stage = $offer->stage();
        $same = true;
        if ($stage && $previous->isGarageUs() !== $deal->isGarageUs()) {
            $same = false;
            // Поставщик уже согласовал (маршрут за «Согласием менеджера») — снова на согласие: менеджер жмёт исход своей ветки
            // («Беру в работу» / «Забираю в гараж»), письмо о покупке заново не пишется (13.11.2026, гараж Сергея Николаева:
            // «платим мы» сменили на «платит менеджер»). Иначе — вход сделки ветки.
            $confirm = Stage::where('workflow_id', $stage->workflow_id)->with(['exits', 'block'])->get()->first(fn (Stage $s) => $s->asksConsent());
            $stage = $confirm && Parallels::rank($stage) > Parallels::rank($confirm) ? $confirm : ($stage->workflow->dealEntry($deal) ?? $stage);
        }

        return $stage ? ($this->enter)($offer, $stage, $by, ['undo' => false] + ($same ? ['handover' => true] : [])) : $offer;
    }

    /**
     * Параллельная становится главной, когда идущей сделки у машины нет (главную отменили, `TakeParallel`): тот же вход в
     * сделку, что у «Отдать», — состояние «Идёт сделка», маршрут исходом приёма (и сразу к согласию, если поставщик уже
     * согласовал), без маршрута — счета сразу.
     */
    public function promote(Offer $offer, Deal $deal, User $by): Offer
    {
        $offer = $this->enterDeal($offer, $deal, $by);
        $offer->unsetRelation('positions');
        if (! $offer->position(Track::Sale)) {
            ($this->agree)($deal->fresh(), $by);
        }

        return $offer;
    }

    /**
     * В сделку: черновик получает настоящий номер (менеджер видит его, а не временный), состояние — «Идёт сделка».
     * Открытое идёт исходом приёма своего этапа, как раньше принятие; не сдвинулся маршрут (черновик, этап без такого
     * исхода) или его не было — встаёт на вход сделки своего маршрута (`dealEntry`), ветка которого подходит этой сделке.
     */
    private function enterDeal(Offer $offer, Deal $deal, User $by): Offer
    {
        $open = $offer->state === OfferState::Open;
        if (! $open) {
            OfferNumber::reserve($offer);
        }
        $before = $offer->position(Track::Sale)?->stage_id;
        $offer = ($this->changeState)($offer, OfferState::Sold, $by, followRoute: $open);
        $offer->unsetRelation('positions');
        $position = $offer->position(Track::Sale);
        if ($position && $position->stage_id !== $before) {
            return $this->agreedBefore($offer, $deal, $by);
        }
        // Своего маршрута у поставщика нет — маршрут по умолчанию (`Vendor::saleWorkflow`, 22.11.2026): сделка без этапа не встаёт.
        $workflow = $position ? $position->stage->workflow : ($offer->vendor?->is_active ? $offer->vendor->saleWorkflow() : null);
        $entry = $position || $workflow?->is_active ? $workflow?->dealEntry($deal) : null;

        return $entry && $entry->id !== $position?->stage_id ? ($this->enter)($offer, $entry, $by) : $offer;
    }

    /**
     * Поставщик уже согласовал эту машину, а прежний менеджер передумал (06.11.2026, владелец: Tank 300 № 2610152115 —
     * Альфа согласовала 02.11, Макаров «Я передумал», машину приняли от Трофимова, и сделка снова встала на «Письмо о
     * покупке»; «Спросить менеджера» никто не нажал — он же уже нажат, — и Трофимов два с половиной дня не видел вопроса):
     * новая сделка на тех же условиях для поставщика (схема, закупочная, сумма страховой или собственнику) сразу идёт к
     * согласию нового менеджера. С тех пор поставщик отказал, была переоценка или машина уходила из продажи — письмо заново.
     */
    private function agreedBefore(Offer $offer, Deal $deal, User $by): Offer
    {
        $stage = $offer->stage();
        $exit = $stage?->exitsFor(Actor::Staff, $deal)->first(fn ($x) => $x->to?->asksConsent());
        if (! $exit) {
            return $offer;
        }
        $agreed = OfferEvent::where('offer_id', $offer->id)->where('type', OfferEventType::StageEntered)
            ->where('payload->to_id', $exit->to->id)->latest('id')->first();
        $previous = $agreed ? Deal::where('offer_id', $offer->id)->whereKeyNot($deal->id)->where('created_at', '<=', $agreed->created_at)->latest('id')->first() : null;
        if (! $previous || $previous->scheme !== $deal->scheme || (int) $previous->cost !== (int) $deal->cost || $previous->ownerPrice() !== $deal->ownerPrice()) {
            return $offer;
        }
        // Согласие без единого письма поставщику — отметка по ошибке (24.12.2026, `SupplierLetters::contacted`): дальше её не несём.
        $broken = OfferEvent::supplierTalkBroken($offer->id, $agreed->id) || ! SupplierLetters::contacted($offer);

        return $broken ? $offer : ($this->enter)($offer, $exit->to, $by, ['label' => 'Поставщик согласовал '.$agreed->created_at->format('d.m')], $exit);
    }
}
