<?php

namespace App\Offers\Actions;

use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Logistics\TransportEvent;
use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\BidState;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\Events\BidAccepted;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Support\Money;
use App\Users\User;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Отменить аукцион…» (07.12.2026, владелец по ТОНАРу 736723/2026: Екатерина по ошибке передала на аукцион, а машину продали — это
 * сделка Романа по его подтверждению на 1 000 000; «надо продумать возможность отмены передачи на аукцион»). Сделка `via=auction`
 * (`SellToOutsideBuyer::open`) возвращается туда, где была бы без ошибки:
 * - `back` — покупателя и денег ещё нет: сделка отменяется, черновик снова на шаге до передачи («Выбор подтверждения»), живые
 *   подтверждения ждут, как ждали;
 * - `manager` — покупатель назван или деньги пришли: та же сделка (договор, зачёт `credit_deal_id`, шаг) становится сделкой
 *   менеджера по его подтверждению (или новому «Другому менеджеру»). Вознаграждение — что покупатель отдаёт менеджеру наличными
 *   (владелец: «вознаграждение на счёт НИКОГДА не оплачивается»): сумма подтверждения минус пришедшее нам. Счёт за ТС перевыставит
 *   `SyncDealInvoices`, зачёт ляжет в новый.
 * Поставщику само ничего не уходит: письмо «не передавать на аукцион» — строкой шторки (`Template::notToAuction`).
 */
final class UndoAuctionTransfer
{
    public function __construct(private ChangeOfferState $state, private EnterStage $enter, private UpdateDealMoney $money, private Give $give) {}

    /** Идущая сделка аукциона этой машины, которую можно отменить: только админ CRM. */
    public static function dealOf(Offer $offer, ?User $by = null): ?Deal
    {
        if (($by && ! $by->canManageCrm()) || $offer->state !== OfferState::Sold) {
            return null;
        }
        $deal = $offer->deal;

        return $deal && $deal->isActive() && $deal->via === 'auction' && ! $deal->parallel && ! $deal->buyer_id && ! $deal->isGarage() ? $deal : null;
    }

    public static function allows(Offer $offer, ?User $by): bool
    {
        return self::dealOf($offer, $by) !== null;
    }

    /** `back` — ещё на шаге запроса покупателя, без покупателя и без денег; иначе `manager`. */
    public static function mode(Deal $deal): string
    {
        $stage = $deal->offer?->position(Track::Sale)?->stage;
        $paid = $deal->credited() > 0 || $deal->issuedInvoices()->where('paid', '>', 0)->exists();

        return $stage && SellToOutsideBuyer::isAskStage($stage->loadMissing('exits')) && ! $deal->contract?->buyer_user_id && ! $paid ? 'back' : 'manager';
    }

    /** Вознаграждение по умолчанию: сумма подтверждения минус пришедшее нам за ТС и подбор; денег нет — не подставляем. */
    public static function reward(Deal $deal, ?int $amount): ?int
    {
        $credited = (int) round($deal->credited());

        return $amount && $credited > 0 && $amount >= $credited ? $amount - $credited : null;
    }

    public function back(Offer $offer, User $by): Offer
    {
        return DB::transaction(function () use ($offer, $by) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $deal = self::dealOf($offer, $by) ?? throw ValidationException::withMessages(['auction' => 'Сделки аукциона уже нет']);
            if (self::mode($deal) !== 'back') {
                throw ValidationException::withMessages(['auction' => 'Покупатель уже назван или пришли деньги: чья это сделка?']);
            }
            $before = $this->stageBefore($offer, $deal);
            // Сделка отменяется (подтверждения у неё нет — отклонять некого), черновик без аукциона: `auction_at` снят ещё при «Продано».
            $offer = ($this->state)($offer, OfferState::Draft, $by, followRoute: false);
            $offer->log(OfferEventType::Auction, $by, ['undo' => 'draft']);
            if ($before) {
                $offer = ($this->enter)($offer->fresh(), $before, $by, ['undo' => false]);
            }

            return $offer->fresh();
        });
    }

    /** @param  ?Bid  $bid  живое подтверждение; нет — «Другому менеджеру» ($manager за $amount) */
    public function toManager(Offer $offer, User $by, ?Bid $bid, ?User $manager = null, ?int $amount = null, ?int $commission = null): Deal
    {
        return DB::transaction(function () use ($offer, $by, $bid, $manager, $amount, $commission) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $deal = self::dealOf($offer, $by) ?? throw ValidationException::withMessages(['auction' => 'Сделки аукциона уже нет']);
            if ($bid) {
                $bid = Bid::whereKey($bid->id)->lockForUpdate()->firstOrFail();
                if ($bid->offer_id !== $offer->id || $bid->state !== BidState::Active || $bid->isGarage() || ! $bid->amount) {
                    throw ValidationException::withMessages(['auction' => 'Подтверждение уже '.mb_strtolower($bid->state->label())]);
                }
            } else {
                if (! $manager?->canBid()) {
                    throw ValidationException::withMessages(['manager_id' => 'Нужно выбрать менеджера']);
                }
                if (! $amount || $amount < 1) {
                    throw ValidationException::withMessages(['amount' => 'Нужна цена сделки']);
                }
                $bid = PlaceBid::record($offer, $manager, $by, $amount, null, BidKind::Buyer);
            }
            $manager = $bid->user;
            // Не вписали — сумма сделки минус пришедшее нам (деньги пришли), иначе назначат потом («Назначить вознаграждение»).
            $commission ??= self::reward($deal, $bid->amount);
            if ($commission !== null && $commission > $bid->amount) {
                throw ValidationException::withMessages(['commission' => 'Не больше суммы сделки '.Money::rub($bid->amount)]);
            }
            $was = clone $deal;

            $bid->update(['state' => BidState::Accepted, 'decided_at' => now(), 'decided_by' => $by->id]);
            $deal->forceFill(['buyer_id' => $manager->id, 'bid_id' => $bid->id, 'via' => null, 'share' => null])->save();
            // Счёт за ТС — заново от суммы и вознаграждения: ручная сумма на счёт и наличные прежней сделки не про неё.
            $contract = DealContract::for($deal);
            $contract->update(['car_price' => null, 'cash_part' => null]);
            // Покупатель по договору заведён сотрудником («как под себя») — теперь покупатель менеджера: он его видит и ведёт.
            $buyer = $contract->buyer;
            if ($buyer && ! $buyer->manager?->isManager()) {
                $buyer->update(['manager_id' => $manager->id]);
            }
            // Договор ушёл поставщику на прежнюю сумму — менеджеру его заново «Отправить менеджеру» уже на новую.
            if ($contract->shown_at && ShowToManager::canRecallContract($deal)) {
                $contract->update(['shown_at' => null, 'shown_by' => null]);
            }
            $this->pickup($offer, $by);

            $offer->log(OfferEventType::Auction, $by, ['undo' => 'manager', 'manager' => $manager->id]);
            $offer->log(OfferEventType::BidAccepted, $by, array_filter(['bid_id' => $bid->id, 'amount' => $bid->amount, 'commission' => $commission,
                'scheme' => $deal->scheme->value], fn ($v) => $v !== null));

            $deal = $deal->fresh(['offer', 'contract']);
            ($this->money)($deal, $by, $commission, sum: $bid->amount, onTop: false, note: '');
            // Шаг тот же, но ход и просьба — менеджера (у сделки через поставщика ход стоял за поставщиком).
            $this->give->handOver($offer->fresh(), $was, $deal->fresh(), $by);
            BidAccepted::dispatch($bid->fresh(), $by);

            return $deal->fresh();
        });
    }

    /** Шаг, с которого машину передали на аукцион: откуда вошли в «Запрос покупателя у поставщика»; нет — шаг до сделки. */
    private function stageBefore(Offer $offer, Deal $deal): ?Stage
    {
        $ask = SellToOutsideBuyer::askStage($offer);
        $from = $ask ? $offer->events()->where('type', OfferEventType::StageEntered->value)->where('payload->to_id', $ask->id)
            ->latest('id')->first()?->payload['from_id'] ?? null : null;
        $stages = $offer->vendor?->workflow(Track::Sale)?->stages()->with(['exits', 'block'])->get() ?? collect();

        return $stages->firstWhere('id', $from) ?? $stages->first(fn (Stage $s) => $s->beforeDeal());
    }

    /**
     * Вывоз, что сделка аукциона закрыла «Забрал аукцион» (`AuctionPickup`), — снова за тем, кто его вёз: исполнитель и канал из
     * записи до аукциона. Машина у покупателя — вывоз остаётся доставленным.
     */
    private function pickup(Offer $offer, User $by): void
    {
        $t = Transport::where('car_id', $offer->car_id)->where('channel', Channel::Auction->value)->latest('id')->first();
        $prev = $t?->events()->where('type', 'auction')->latest('id')->first()?->payload['was'] ?? null;
        if (! $t || ! $prev) {
            return;
        }
        $t->update(['channel' => $prev['channel'] ?? null, 'executor_id' => $prev['executor_id'] ?? null, 'logist_id' => $prev['logist_id'] ?? null,
            'cost' => $prev['cost'] ?? null, 'distance_km' => $prev['distance_km'] ?? null]);
        TransportEvent::record($t, 'auction_off', $by);
    }
}
