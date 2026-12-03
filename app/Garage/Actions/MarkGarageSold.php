<?php

namespace App\Garage\Actions;

use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Events\GarageChanged;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Actions\UpdateDealMoney;
use App\Offers\DealContract;
use App\Offers\Margin;
use App\Support\Money;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Продана. Менеджер жмёт «Продаю» из «В продаже» и пишет только цену — её не отклоняем, нам в Telegram:
 * назначить вознаграждение и выставить счёт. Сотрудник вносит итог с любого рабочего этапа — когда сделка со
 * страховой закрыта. Покупатель с гаражом (20.10.2026, владелец: «только отметка») — «Продана» без суммы: он
 * платит свою цену счётом, сколько выручил — не наше; счёт уже оплачен — расчёт закрыт сразу.
 */
final class MarkGarageSold
{
    /** @param  array  $mark  пометка строки «Продана» в «Истории» — у догадки по выписке (`SellFromStatement`) */
    public function __invoke(Car $car, array $data, User $by, array $mark = []): Car
    {
        if ($car->isFrozen()) {
            throw ValidationException::withMessages(['sold_price' => 'По ТС выставлен счёт: сначала аннулируйте его']);
        }
        $staff = $by->garageStaff();
        if ($car->papersPending()) {
            throw ValidationException::withMessages(['sold_price' => 'Покупка ещё не закрыта: продавать рано']);
        }
        if ($staff ? ! $car->state->isWorking() : ($car->state !== CarState::Selling || $car->manager_id !== $by->id)) {
            // ТС ещё не забрали (27.11.2026, 467056: «Продать можно ТС в продаже» в CRM у машины, что ждёт вывоза, — непонятно почему).
            throw ValidationException::withMessages(['sold_price' => $car->state === CarState::Waiting
                ? 'ТС ещё не забрали: продать можно после «Забрал»' : 'Продать можно ТС в продаже']);
        }

        $buyer = $car->forBuyer();
        // Лишний ноль и продажа в минус — переспрос (12.11.2026: Haval 10 000 000 при закупочной 476 190), как цена в CRM
        // (`Margin::check`, согласие `price_ok`, форма ставит его сама после ошибки `price_check`).
        $check = $buyer ? null : Margin::check((int) $data['sold_price'], $car->deal?->cost);
        if ($check && in_array($check['tone'], ['typo', 'loss'], true) && empty($data['price_ok'])) {
            throw ValidationException::withMessages(['sold_price' => $check['title'], 'price_check' => $check['tone']]);
        }
        $car->moveTo(CarState::Sold, [
            'sold_price' => $buyer ? null : $data['sold_price'],
            'sold_at' => $data['sold_at'] ?? now(),
            'buyer_name' => $staff ? ($data['buyer_name'] ?? null) : null,
            'buyer_phone' => $staff ? ($data['buyer_phone'] ?? null) : null,
        ], $by, $mark);
        // Совкомбанк (10.10.2026): цена продажи — цена сделки и договора; счёт ПРАЙМ и договор встанут, когда менеджер назовёт
        // покупателя, а мы — его вознаграждение (`SyncDealInvoices`).
        if ($car->settledByDeal()) {
            $deal = $car->deal;
            // Продали за другую цену (после «Не продана») — прежнее вознаграждение считали от прежней, ставим заново.
            $repriced = $deal->amount !== null && $deal->amount !== (int) $data['sold_price'];
            $deal->update(['amount' => (int) $data['sold_price']]);
            DealContract::for($deal)->update(['price' => DealContract::priceFor($deal->fresh())]);
            // Вознаграждение — сразу по доле менеджера (12.11.2026, `Deal::suggestedCommission`): «Назначить вознаграждение»
            // висело у четырёх продаж; поправить — прежней шторкой «Изменить» в CRM. Счета пересобирает `UpdateDealMoney`.
            // Посчитанное заранее (`commission`, догадка по выписке — `SellFromStatement`) — оно.
            $deal = $deal->fresh();
            $fee = isset($data['commission']) ? (int) $data['commission'] : $deal->suggestedCommission();
            if (($deal->commission === null || $repriced || isset($data['commission'])) && $deal->moneyEditable() && $fee !== null) {
                app(UpdateDealMoney::class)($deal, $by, $fee, note: $mark && $fee === 0 ? 'Вознаграждение не знаем — догадка по выписке'
                    : 'Вознаграждение '.Money::rub($fee).': менеджеру '.(100 - $deal->ourGarageShare()).' % навара'.($mark ? ' — догадка по выписке' : ''));
            } else {
                app(SyncDealInvoices::class)($deal, $by);
            }
        }
        if ($buyer && $car->buyerPaid()) {
            $car->moveTo(CarState::Settled, ['settled_at' => now()], $by);
        }
        GarageChanged::dispatch($car);

        // Ход в чате (03.12.2026, `ManagerSays`): «Продана за 1 600 000 ₽» или «Продаю».
        $sold = $car->fresh();
        \App\Chats\ManagerSays::garage($car, $by, $sold->sold_at ? 'Продана'.($sold->sold_price ? ' за '.\App\Support\Money::rub((int) $sold->sold_price) : '') : 'Продаю');

        return $car;
    }
}
