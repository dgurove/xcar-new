<?php

namespace App\Billing\Actions;

use App\Chats\ManagerSays;
use App\Billing\Events\PaymentClaimed;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Support\Money;
use App\Support\Nav;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Менеджер сообщает об оплате: сумма, дата, переводом или наличными. Документ об оплате у перевода на ПРАЙМ по желанию —
 * поступление найдёт выписка; на Р.О.С. — обязателен, его проверяем руками (`PayChoice`, `Payment::staffChecks`, 04.12.2026). В `paid` не входит, пока сотрудник или выписка не подтвердят;
 * заявить можно не больше, чем остаток за вычетом уже заявленного.
 */
final class ClaimPayment
{
    public function __invoke(Invoice $invoice, User $by, float $amount, ?CarbonInterface $at, ?UploadedFile $slip = null, ?string $ref = null, PaymentSource $source = PaymentSource::Bank): Payment
    {
        Nav::forgetStaffCounts();
        $payment = DB::transaction(function () use ($invoice, $by, $amount, $at, $slip, $ref, $source) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $source === PaymentSource::Cash && $invoice = IssueFeeContract::forCash($invoice, $by);
            if ($invoice->state !== InvoiceState::Issued || $invoice->isOwed()) {
                throw ValidationException::withMessages(['amount' => 'Счёт '.mb_strtolower($invoice->state->label())]);
            }
            $left = round($invoice->remaining() - $invoice->claimed(fresh: true), 2);
            $amount = round($amount, 2);
            if ($amount <= 0 || $amount > $left + 0.005) {
                throw ValidationException::withMessages(['amount' => 'Не больше '.Money::rub(max(0, $left))]);
            }
            $payment = Payment::create([
                'invoice_id' => $invoice->id, 'party_id' => $invoice->party_id, 'amount' => $amount, 'paid_at' => Carbon::instance($at ?? now())->toDateString(),
                'source' => $source, 'ref' => $ref, 'state' => PaymentState::Claimed, 'created_by' => $by->id,
            ]);
            if ($slip) {
                $payment->addMedia($slip)->toMediaCollection('slip');
            }

            return $payment;
        });
        // Кому ушли деньги по чеку: не продавцу счёта — красным у «Поступила» (`SlipPayee`, 12.12.2026).
        $slip && \App\Billing\SlipPayee::mark($payment);
        // Ход сделки в чате (03.12.2026, `ManagerSays`): «Оплатил 150 000 ₽» с документом об оплате, «Отдал наличными …» — от него.
        $deal = $invoice->deal;
        if ($deal && $deal->offer && $by->id === $deal->buyer_id) {
            $sum = Money::rub($payment->amount);
            ManagerSays::post($deal->offer, $by, $source === PaymentSource::Cash ? 'Отдал наличными '.$sum : 'Оплатил '.$sum, null, $payment->getMedia('slip'));
        }
        PaymentClaimed::dispatch($payment, $by);

        return $payment;
    }
}
