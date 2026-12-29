<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Events\GarageChanged;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Deal;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Цена продажи и вознаграждение покупателя с гаражом (26.11.2026, владелец: «он не должен нигде видеть цену закупа; цену продажи для
 * того покупателя он назначает сам либо мы за него»; 27.11.2026 по Tiggo: «продаёт за 900, вложил 123 — отнимаем, 50 его комиссия —
 * отнимаем, остальное по счёту на ПРАЙМ»). Цена продажи — `deals.amount`, вознаграждение — `deals.commission`; договор и счёт его
 * клиенту — `Deal::holderNet` (цена − его расходы − вознаграждение). Его цена гаража (`garage_cars.buyer_price`) — наш нижний предел
 * суммы счёта, ему не видна: ниже держателю — отказ без суммы, сотрудник ставит любую. Её при отдаче не назвали (29.12.2026) —
 * предел — наша нынешняя закупка, тоже без суммы (`Car::holderFloor`).
 */
final class SetGarageSalePrice
{
    public function __construct(private SyncDealInvoices $sync) {}

    /** @param  ?bool  $onTop  вознаграждение сверху суммы (тумблер «в сумме», `Deal::rewardOnTop`); null — тумблер сделки */
    public function __invoke(Car $car, int $price, User $by, ?int $commission = null, ?bool $onTop = null): Car
    {
        $deal = $car->deal;
        if ($deal?->buyerLater()) {
            return $this->later($car, $price, $by);
        }
        if (! $car->forBuyer() || ! $deal) {
            throw ValidationException::withMessages(['sale_price' => 'ТС не у покупателя']);
        }
        if ($car->state === CarState::Settled) {
            throw ValidationException::withMessages(['sale_price' => 'Расчёт закрыт']);
        }
        if ($car->buyerHasPaid()) {
            throw ValidationException::withMessages(['sale_price' => 'По счёту уже есть оплата: цену не поменять']);
        }
        $commission ??= $deal->commission;
        $onTop ??= $deal->rewardOnTop();
        $spent = (int) round($car->extraSpent(\App\Garage\Payer::Manager));
        // В сумме вознаграждение вычитается из цены, сверху — нет: счёт его клиенту (`Deal::holderNet`) — сумма минус расходы.
        if ($commission !== null && ! $onTop && $commission > $price - $spent) {
            throw ValidationException::withMessages(['sale_commission' => 'Вознаграждение больше, чем остаётся после расходов']);
        }
        if (! $by->garageStaff()) {
            $floor = $car->holderFloor();
            // Ни «Отдаём за», ни закупочной — сравнить не с чем, цену ставим мы.
            if (! $floor || $price - $spent - ($onTop ? 0 : (int) $commission) < $floor) {
                throw ValidationException::withMessages(['sale_price' => $floor ? 'Слишком низкая цена' : 'Сумму сделки пока назначает XCAR']);
            }
        }
        [$was, $wasCommission, $wasTop] = [$deal->salePrice(), $deal->commission, $deal->rewardOnTop()];
        if ($was !== null && $was === $price && $wasCommission === $commission && $wasTop === $onTop) {
            return $car;
        }
        $deal->update(['amount' => Deal::totalFor($price, $commission, $onTop), 'commission' => $commission, 'reward_on_top' => $onTop]);
        $deal->offer->log(OfferEventType::Note, $by, ['text' => 'Сумма сделки '.Money::rub($price).($was !== null && $was !== $price ? ' (была '.Money::rub($was).')' : '')
            .($commission !== null ? ', вознаграждение покупателя '.Money::rub($commission).($onTop ? ' сверху' : '') : '')]);
        // Договор и неоплаченный счёт — на новую цену.
        ($this->sync)($deal->fresh(), $by);
        GarageChanged::dispatch($car);

        // Ход в чате (03.12.2026, `ManagerSays`).
        \App\Chats\ManagerSays::garage($car, $by, 'Сумма сделки '.\App\Support\Money::rub($price));

        return $car;
    }

    /**
     * Гараж менеджера, покупатель и цена потом (`Deal::buyerLater`, 03.12.2026, владелец: «должна быть возможность ввести цену
     * продажи»): цену называет менеджер или мы, когда нашли покупателя; вознаграждение — только мы («только руками»). Деньги —
     * одной дверью с шторкой CRM (`UpdateDealMoney`): договор, счёт и подбор встают по новой цене.
     */
    private function later(Car $car, int $price, User $by): Car
    {
        $deal = $car->deal;
        if (! $deal->isActive() || $car->isSold()) {
            throw ValidationException::withMessages(['sale_price' => 'Сделка уже закрыта']);
        }
        if ($deal->salePrice() === $price) {
            return $car;
        }
        // Менеджеру единого счёта ПРАЙМ — без неё: её слова называют закупочную (07.12.2026, `Deal::hidesCost`).
        $check = ! $by->canEditDeals() && $deal->hidesCost() ? null : \App\Offers\Margin::check($price, $deal->cost === null ? null : (int) $deal->cost);
        // Лишний ноль — переспрос словами; «в минус» не держим: цену назвал тот, кто продаёт.
        if ($check && $check['tone'] === 'typo') {
            throw ValidationException::withMessages(['sale_price' => $check['title']]);
        }
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $by, $deal->commission, sum: $price);
        GarageChanged::dispatch($car->fresh());
        \App\Chats\ManagerSays::garage($car, $by, 'Цена продажи '.Money::rub($price));

        return $car;
    }
}
