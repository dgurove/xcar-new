<?php

namespace App\Garage\Actions;

use App\Chats\ManagerSays;
use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Events\GarageChanged;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Actions\UpdateDealMoney;
use App\Offers\Deal;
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
        // Менеджеру единого счёта ПРАЙМ — без неё (07.12.2026, `Deal::hidesCost`): её слова называют закупочную; цену проверим мы.
        $check = $buyer || (! $staff && $car->deal?->hidesCost()) ? null : Margin::check((int) $data['sold_price'], $car->deal?->cost);
        if ($check && in_array($check['tone'], ['typo', 'loss'], true) && empty($data['price_ok'])) {
            throw ValidationException::withMessages(['sold_price' => $check['title'], 'price_check' => $check['tone']]);
        }
        // Совкомбанк (10.10.2026): цена продажи — цена сделки и договора; счёт ПРАЙМ и договор встанут, когда менеджер назовёт
        // покупателя, а мы — его вознаграждение (`SyncDealInvoices`). Деньги считаются до «Продана»: ошибка суммы — без смены этапа.
        $money = $car->settledByDeal() && ! $buyer ? $this->money($car->deal, $data, $mark) : null;
        $car->moveTo(CarState::Sold, [
            'sold_price' => $buyer ? null : $data['sold_price'],
            'sold_at' => $data['sold_at'] ?? now(),
            'buyer_name' => $staff ? ($data['buyer_name'] ?? null) : null,
            'buyer_phone' => $staff ? ($data['buyer_phone'] ?? null) : null,
        ], $by, $mark);
        if ($money) {
            ['deal' => $deal, 'sum' => $sum, 'onTop' => $onTop, 'fee' => $fee, 'note' => $note, 'reset' => $reset] = $money;
            if ($deal->moneyEditable()) {
                // Счета и договор пересобирает `UpdateDealMoney`; вознаграждение прежнее — без записи в «Историю» (`note` пустая).
                app(UpdateDealMoney::class)($deal, $by, $reset ? $fee : $deal->commission, note: $note ?? '', sum: $sum, onTop: $onTop);
            } else {
                $deal->update(['amount' => Deal::totalFor($sum, $reset ? $fee : $deal->commission, $onTop), 'reward_on_top' => $onTop] + ($reset ? ['commission' => $fee] : []));
                DealContract::for($deal)->update(['price' => DealContract::priceFor($deal->fresh())]);
                app(SyncDealInvoices::class)($deal->fresh(), $by);
            }
        }
        if ($buyer && $car->buyerPaid()) {
            $car->moveTo(CarState::Settled, ['settled_at' => now()], $by);
        }
        GarageChanged::dispatch($car);

        // Ход в чате (03.12.2026, `ManagerSays`): «Продана за 1 600 000 ₽» или «Продаю».
        $sold = $car->fresh();
        $deal = $sold->settledByDeal() ? $sold->deal?->fresh() : null;
        $top = $deal && $deal->rewardOnTop() && $deal->commission ? ', вознаграждение сверху '.Money::rub((int) $deal->commission) : '';
        ManagerSays::garage($car, $by, $sold->sold_at ? 'Продана'.($sold->sold_price ? ' за '.Money::rub((int) $sold->sold_price).$top : '') : 'Продаю');

        return $car;
    }

    /**
     * Деньги продажи гаражной Совкомбанка. Тумблер «в сумме» (04.12.2026, владелец по 235): прислан — он, нет — тумблер сделки
     * (гараж Совкомбанка — сверху). Вознаграждение — только вписанное, 0 тоже (07.12.2026, владелец по 819056: «модераторы не
     * думают, тыкают, что высвечивается» — Алина отправила счёт, а «сверху» молча стало 0): не вписали — не назначено (null), в
     * ходе сделки первым «Назначить вознаграждение», счёт и договор до него не уходят (`Deal::invoiceGap`, `ShowToManager`). Ни 0
     * «сверху», ни доли менеджера «в сумме» (12.11.2026 — `Deal::suggestedCommission`) сами не ставятся. Продали заново по другой
     * цене или переключили тумблер без вписанного — снова не назначено.
     *
     * @return array{deal: Deal, sum: int, onTop: bool, fee: ?int, note: ?string, reset: bool}
     */
    private function money(Deal $deal, array $data, array $mark): array
    {
        $sum = (int) $data['sold_price'];
        $onTop = isset($data['reward_on_top']) ? (bool) $data['reward_on_top'] : $deal->rewardOnTop();
        $given = isset($data['commission']) && $data['commission'] !== '' && $data['commission'] !== null;
        $fee = $given ? (int) $data['commission'] : null;
        // Продали за другую цену (после «Не продана») или переключили тумблер — прежнее вознаграждение не в счёт: вписанное или снова
        // не назначено.
        $repriced = $deal->salePrice() !== null && ($deal->salePrice() !== $sum || $deal->rewardOnTop() !== $onTop);
        $reset = $given || ($repriced && $deal->commission !== null);
        $reward = $reset ? $fee : $deal->commission;
        if (! $onTop && $reward !== null && $reward > $sum) {
            throw ValidationException::withMessages(['commission' => 'Не больше суммы сделки '.Money::rub($sum)]);
        }
        $note = match (true) {
            ! $reset && $deal->commission === null => 'Вознаграждение не назначено',
            ! $reset => null,
            $fee === null => 'Вознаграждение не назначено: продали по другой цене',
            $onTop => 'Вознаграждение '.Money::rub($fee).' сверху',
            default => 'Вознаграждение '.Money::rub($fee).' в сумме',
        };

        return ['deal' => $deal, 'sum' => $sum, 'onTop' => $onTop, 'fee' => $reset ? $fee : null, 'note' => $note, 'reset' => $reset];
    }
}
