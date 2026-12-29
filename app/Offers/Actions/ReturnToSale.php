<?php

namespace App\Offers\Actions;

use App\Garage\Car as GarageCar;
use App\Garage\Events\GarageChanged;
use App\Logistics\Point;
use App\Logistics\Transport;
use App\Offers\AudienceRules;
use App\Offers\Binding;
use App\Offers\CarPlace;
use App\Offers\DealState;
use App\Offers\Margin;
use App\Offers\Offer;
use App\Offers\Pricing;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Вернуть в продажу» (11.10.2026, владелец: «отдали в сделку либо в гараж — и нигде нет кнопки обратно в продажу», «с
 * возможностью переоценить — новая закупочная, заявленная и продажная»): машина в сделке или в гараже снова открыта
 * менеджерам с новыми ценами. Идущая сделка отменяется (`CancelDeal`: подтверждение снова ждёт, неоплаченные счета
 * гаснут), строка гаража стирается; цены — `UpdateOffer`, публикация — `ChangeOfferState` (срок приёма — новый).
 * Гаражная машина, по которой менеджер уже тратил или продал её, — не молча: сначала разбирают расходы и продажу.
 * Так же — черновик с аукциона («Вернуть в продажу…», 13.10.2026): цены, срок приёма и «Кому показывать» одной шторкой,
 * и черновик после приёма без подтверждений (вкладка «Без подтверждений», 06.11.2026, `unsold`).
 * Машина уже стоит у менеджера (21.10.2026, Иван Заикин: взял в гараж, привёз, чинить не стал — «отдать другому в
 * продажу») — `$stays`: она остаётся у него (`offers.held_by`), новая сделка забирает её у него; город и адрес осмотра —
 * его (`$where`).
 */
final class ReturnToSale
{
    public function __construct(private UpdateOffer $update, private ChangeOfferState $change, private CancelDeal $cancel) {}

    /**
     * @param  array{floor_price?: ?int, publish_price?: ?int, asking_price?: ?int, min_bid_price?: ?int, min_bid_share?: ?float}  $prices
     * @param  ?CarbonInterface  $closeAt  до когда приём (шторка «Отменить сделку → В продажу»); пусто — через 3 дня в 17:00
     * @param  ?array  $audience  волны «Кому показывать» (`AudienceRules`); null — не трогать, [] — как у вендора
     * @param  array{settlement_id?: ?int, inspection_address?: ?string}  $where  где машина стоит, когда она остаётся у менеджера
     */
    /**
     * Приём кончился без подтверждений — черновик во вкладке «Без подтверждений» (06.11.2026, владелец: «удобно решить —
     * снова публиковать, для кого и на какой срок, или архивировать»): плашка окошка и пачка вкладки возвращают его сюда же.
     */
    /**
     * Подсказки новой цены продажи от прежней (подтверждений не было — чаще всего дорого): «−5 %» и «−10 %» — доля разницы прежней цены и
     * закупочной (`Pricing::spreadOff`), вниз до 10 000; «−50 000»; «Как было» — сама прежняя. Ниже закупочной и `Pricing::MIN` подсказки
     * нет; две дали одну цену — остаётся последняя. Без закупочной разницы нет — и процентов тоже. Плашка «Без подтверждений» и «Цены»
     * машины, что вернулась (`ReviveClosed`).
     *
     * @return array<string, int>
     */
    public static function hints(int $asking, int $floor): array
    {
        if ($asking <= 0) {
            return [];
        }
        $cut = fn (int $percent) => (int) (floor(($asking - Pricing::spreadOff($asking, $floor, $percent)) / Pricing::HINT_STEP) * Pricing::HINT_STEP);
        $hints = ($floor > 0 && $asking > $floor ? ['−5 %' => $cut(5), '−10 %' => $cut(10)] : []) + ['−50 000' => $asking - 50000, 'Как было' => $asking];

        return array_flip(array_flip(array_filter($hints, fn ($v) => $v >= Pricing::MIN && ! Margin::below($v, $floor))));
    }

    public static function unsold(Offer $offer): bool
    {
        // Без закупочной (оценочная с парковки снята, `ParkValue`) — сначала «Цены» по шагам, как у «Без закупочной».
        return $offer->state === OfferState::Draft && $offer->intake_closed_at !== null && $offer->floor_price > 0 && ! $offer->slot_at && ! $offer->onAuction();
    }

    public function __invoke(Offer $offer, User $by, array $prices, ?CarbonInterface $closeAt = null, ?array $audience = null, bool $stays = false, array $where = []): Offer
    {
        $auction = $offer->onAuction();
        if (! $auction && ! self::unsold($offer) && ! in_array($offer->state, [OfferState::Sold, OfferState::Garage], true)) {
            throw ValidationException::withMessages(['state' => 'ТС не в сделке, не в гараже, не на аукционе и не после приёма без подтверждений']);
        }
        $car = GarageCar::where('offer_id', $offer->id)->first();
        if ($car?->isSold()) {
            throw ValidationException::withMessages(['state' => 'Менеджер уже продал ТС из гаража: сначала нужно снять продажу']);
        }
        // У покупателя с гаражом расходы — его (20.10.2026): машину у него забрать можно, пока он не платил.
        if ($car?->forBuyer() ? $car->buyerHasPaid() : $car?->costs()->exists()) {
            throw ValidationException::withMessages(['state' => $car->forBuyer() ? 'Покупатель уже платил: сначала нужно вернуть оплату' : 'По ТС в гараже есть расходы: сначала их нужно убрать']);
        }

        if ($error = Binding::closeError($offer, $closeAt)) {
            throw ValidationException::withMessages(['bids_close_at' => $error]);
        }

        // Кто держит машину — до того, как сделка и строка гаража уйдут: потом его не узнать.
        $holder = $stays && $offer->car_place === CarPlace::Keeper ? $offer->standsWith() : null;

        return DB::transaction(function () use ($offer, $by, $prices, $car, $closeAt, $audience, $auction, $holder, $where) {
            // Гаражная сделка — и закончившаяся (машина уже в гараже), как у «Отдали по ошибке»: машины у менеджера больше
            // нет, «завершённой» сделки без неё в его истории не остаётся. Строка гаража уходит здесь же: `CancelDeal`
            // молча снимает только ждущую машину без расходов.
            $deal = $car?->deal ?? $offer->deal()->first();
            if ($deal && $deal->state !== DealState::Cancelled) {
                // Подтверждение победителя снова ждёт (12.10.2026): менеджер его не отзывал, сорвалась сделка.
                // Вывоз не отменяется (12.11.2026, владелец: «чтобы пока был вывоз — она продавалась»).
                ($this->cancel)($deal, $by, keepCar: true, keepBid: true, keepPickup: true);
                $offer->unsetRelation('deal');
            }
            if ($car) {
                $car->delete();
                GarageChanged::dispatch($car);
                // Везли к менеджеру гаража — его больше нет: куда везти, решат логистика и новая сделка («пока неизвестно»).
                // Стоит у него и остаётся (`$holder`) — вывоз не трогаем.
                $open = $holder ? null : Transport::openFor($offer);
                if ($open && ! $open->taken() && $open->destination === Point::Keeper) {
                    $open->update(['destination' => null]);
                }
            }
            // Заявленная пустая — снова от закупочной (`Offer::declaredPrice`), поэтому null пишется как есть. Пустая
            // закупочная — прежняя: стереть её шторкой нельзя (приборка 26.10.2026).
            $data = array_intersect_key($prices, array_flip(['floor_price', 'publish_price', 'asking_price', 'min_bid_price', 'min_bid_share']));
            if (($data['floor_price'] ?? null) === null) {
                unset($data['floor_price']);
            }
            if ($audience !== null) {
                $data['audience_rules'] = AudienceRules::own($audience, $offer->vendor);
            }
            if ($holder) {
                $data += array_intersect_key($where, array_flip(['settlement_id', 'inspection_address']));
            }
            // Переоценка админом в этой же шторке — решение принято здесь: закупочная пишется сразу, а не встаёт переоценкой
            // на решение из-за подтверждения победителя, что снова ждёт (`CancelDeal keepBid`). Его закупочная — своя (`bids.cost`).
            ($this->update)($offer, $data, $by, repricing: true);
            if ($holder) {
                Offer::whereKey($offer->id)->update(['held_by' => $holder->id]);
                $offer->log(OfferEventType::Note, $by, ['text' => 'Стоит у '.$holder->shortName().', забирать у него']);
            }

            // Приём — выбранный срок, иначе заново, как у публикации (через 3 дня в 17:00, `ChangeOfferState`).
            Offer::whereKey($offer->id)->update(['bids_close_at' => $closeAt?->isFuture() ? $closeAt : null]);
            // С аукциона (13.10.2026): `auction_at` гасит сам переход из черновика, в «Истории» — куда ушла.
            if ($auction) {
                $offer->log(OfferEventType::Auction, $by, ['off' => true, 'to' => 'sale']);
            }

            return ($this->change)($offer->refresh(), OfferState::Open, $by);
        });
    }
}
