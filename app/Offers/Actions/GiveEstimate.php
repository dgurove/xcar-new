<?php

namespace App\Offers\Actions;

use App\Offers\Estimate;
use App\Offers\EstimateLock;
use App\Offers\EstimateState;
use App\Offers\Events\EstimateGiven;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Support\Nav;
use App\Users\User;
use Illuminate\Validation\ValidationException;

/**
 * Менеджер оценил: оценка — ориентир админу под полем цены продажи, не цена. Поправить можно, пока админ не решил;
 * просроченная оценка тоже принимается — просьба висит, пока её не закроют.
 */
final class GiveEstimate
{
    public function __invoke(Estimate $estimate, int $amount, User $by): Estimate
    {
        if (! $estimate->isOpen() || $estimate->user_id !== $by->id) {
            throw ValidationException::withMessages(['amount' => 'Оценка уже не нужна']);
        }
        // «Оценить» — кнопка «Предложений», у замороженного подо льдом (01.12.2026, `Freezes`).
        \App\Offers\Debts\Freezes::guard($by);
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Укажите цену']);
        }
        // Не ниже заявленной (11.10.2026, владелец); «Согласен» с ценой XCAR не проверяется. Заявленную ему скрыли — без суммы.
        $declared = $estimate->offer->declaredPrice();
        $agrees = $estimate->isCorrection() && $amount === $estimate->base_price;
        if ($declared && $amount < $declared && ! $agrees) {
            throw ValidationException::withMessages(['amount' => $estimate->showsDeclared()
                ? 'Не ниже заявленной '.Money::rub($declared) : 'Оценка ниже допустимой']);
        }
        if ($estimate->isGiven() && $estimate->amount === $amount) {
            return $estimate;
        }
        $estimate->update(['state' => EstimateState::Given, 'amount' => $amount, 'estimated_at' => now()]);
        $estimate->offer->log(OfferEventType::Estimate, $by, array_filter(['do' => 'given', 'amount' => $amount, 'agreed' => $estimate->agreed() ?: null]));
        // Оценил — его дело сделано: никто больше не оценивает — запрет шеринга и знак снимаются (`EstimateLock`).
        EstimateLock::release($estimate->offer);
        Nav::forgetStaffCounts();
        EstimateGiven::dispatch($estimate, $by);
        // Эксклюзив сам в продажу не выводит (07.11.2026, владелец: «админ должен проверить оценку и тогда уже опубликовать
        // только для него»): оценка ждёт в «На оценке у менеджеров», «Взять» админа — цена и продажа ему одному (`FirstLook`).

        return $estimate;
    }
}
