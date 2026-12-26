<?php

namespace App\Billing\Actions;

use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Billing\PaymentSource;
use App\Offers\Deal;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Оплата получена» на «Проверке оплаты подбора» (25.12.2026): отметка — настоящая оплата остатка счетов с подбором, а не только шаг
 * (до того сделка закрывалась, а подбор висел в «Нет оплаты подбора»). Дальше сделка идёт сама (`FeeGate::release`).
 */
final class TakeFee
{
    public function __construct(private RecordPayment $pay) {}

    public function __invoke(Deal $deal, User $by): void
    {
        if (! FeeTakers::allows($by)) {
            throw ValidationException::withMessages(['exit' => FeeTakers::why()]);
        }
        DB::transaction(function () use ($deal, $by) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $bills = FeeGate::bills($deal);
            if ($bills->isEmpty()) {
                throw ValidationException::withMessages(['exit' => 'Счёта за подбор нет, сначала нужно назначить сумму и отправить ссылку']);
            }
            // Подбор внутри счёта за ТС, а сама ТС ещё не оплачена: одной кнопкой чужие деньги не пишем.
            if ($bills->contains(fn (array $row) => $row['invoice']->remaining() > $row['left'] + 0.01)) {
                throw ValidationException::withMessages(['exit' => 'Счёт за ТС вместе с подбором ещё не оплачен, оплату нужно отметить у самого счёта']);
            }
            foreach ($bills as $row) {
                ($this->pay)($row['invoice'], $by, $row['invoice']->remaining(), now(), PaymentSource::Bank, note: 'Оплата получена, шаг проверки подбора');
            }
        });
    }
}
