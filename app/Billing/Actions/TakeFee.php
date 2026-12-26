<?php

namespace App\Billing\Actions;

use App\Billing\Events\PaymentConfirmed;
use App\Billing\FeeGate;
use App\Billing\FeeTakers;
use App\Billing\Invoice;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\User;
use App\Workflow\Outcome;
use App\Workflow\Track;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Оплата получена» на «Проверке оплаты подбора» (25.12.2026): отметка — настоящая оплата остатка счетов с подбором, а не только шаг
 * (до того сделка закрывалась, а подбор висел в «Нет оплаты подбора»). Менеджер сообщил об оплате — его заявка и становится оплатой:
 * с его суммой, датой, «наличными» и документом. Дальше сделка идёт сама (`FeeGate::release`).
 */
final class TakeFee
{
    public function __construct(private RecordPayment $pay) {}

    public function __invoke(Deal $deal, Outcome $exit, User $by): void
    {
        if (! FeeTakers::allows($by)) {
            throw ValidationException::withMessages(['exit' => FeeTakers::why()]);
        }
        DB::transaction(function () use ($deal, $exit, $by) {
            // Как у `TakeExit`: сделку могли увести с шага другой кнопкой, а страница открыта с утра.
            $offer = Offer::whereKey($deal->offer_id)->lockForUpdate()->firstOrFail();
            if ($offer->positions()->where('track', Track::Sale)->value('stage_id') !== $exit->stage_id) {
                throw ValidationException::withMessages(['exit' => 'Предложение уже не на этом этапе']);
            }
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
                $this->settle($row['invoice'], $by);
            }
        });
    }

    private function settle(Invoice $invoice, User $by): void
    {
        $claims = Payment::where('invoice_id', $invoice->id)->where('state', PaymentState::Claimed)->whereNull('voided_at')->orderBy('id')->get();
        foreach ($claims as $claim) {
            $left = $invoice->refresh()->remaining();
            if ($left <= 0.005) {
                return;
            }
            $payment = ($this->pay)($invoice, $by, min((float) $claim->amount, $left), $claim->paid_at, $claim->source, $claim->ref, $claim->note, $claim);
            PaymentConfirmed::dispatch($payment, $by);
        }
        if (($left = $invoice->refresh()->remaining()) > 0.005) {
            ($this->pay)($invoice, $by, $left, now(), PaymentSource::Bank, note: 'Оплата получена, шаг проверки подбора');
        }
    }
}
