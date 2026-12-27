<?php

namespace App\Billing\Actions;

use App\Billing\Events\PaymentRecorded;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Ledger;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Park\EventType;
use App\Support\Money;
use App\Support\Nav;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Оплата частями; не больше остатка; при нуле остатка счёт оплачен. Заявка менеджера (`$claim`) становится этой оплатой, а не второй строкой. */
final class RecordPayment
{
    public function __invoke(Invoice $invoice, User $by, float $amount, ?CarbonInterface $at = null, PaymentSource $source = PaymentSource::Bank, ?string $ref = null, ?string $note = null, ?Payment $claim = null): Payment
    {
        Nav::forgetStaffCounts();
        $payment = DB::transaction(function () use ($invoice, $by, $amount, $at, $source, $ref, $note, $claim) {
            // Робот эквайринга и выписки смотрит без области демо: счёт уже выбран, прятать его здесь не от кого.
            $invoice = Invoice::withoutGlobalScope('demo')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $source === PaymentSource::Cash && $invoice = IssueFeeContract::forCash($invoice, $by);
            if ($invoice->state !== InvoiceState::Issued) {
                throw ValidationException::withMessages(['amount' => 'Счёт '.mb_strtolower($invoice->state->label())]);
            }
            $amount = round($amount, 2);
            if ($amount <= 0 || $amount > $invoice->remaining() + 0.005) {
                throw ValidationException::withMessages(['amount' => 'Не больше остатка '.Money::rub($invoice->remaining())]);
            }
            $row = ['invoice_id' => $invoice->id, 'party_id' => $invoice->party_id, 'amount' => $amount, 'paid_at' => Carbon::instance($at ?? now())->toDateString(), 'source' => $source, 'ref' => $ref, 'note' => $note, 'state' => PaymentState::Confirmed];
            if ($claim) {
                $claim->update($row + ['decided_at' => now()]);
                $payment = $claim;
            } else {
                $payment = Payment::create($row + ['created_by' => $by->id]);
            }
            // Настоящие деньги по счёту сделки раньше «Отправить менеджеру» — номер ему сейчас (`Numbering::assign`); зачёт удержанного — не деньги.
            $numbered = $source !== PaymentSource::Offset && \App\Billing\Numbering::assign($invoice);
            $paid = round($invoice->paid + $amount, 2);
            $invoice->update(['paid' => $paid] + ($paid >= $invoice->total - 0.005 ? ['state' => InvoiceState::Paid, 'paid_at' => $payment->paid_at] : []));
            // Оплачен целиком другими оплатами — заявки «Оплатил» по нему проверять нечего (05.12.2026, Haval Jolion: заявку на 760 000 ₽
            // закрыли наличными и банком руками, а она висела в «Оплатах» и в значке). Гасим тихо: не «Не поступила» менеджеру.
            if ($invoice->state === InvoiceState::Paid) {
                Payment::where('invoice_id', $invoice->id)->where('state', PaymentState::Claimed)->whereNull('voided_at')->whereKeyNot($payment->id)
                    ->update(['voided_at' => now(), 'reject_reason' => 'Счёт оплачен', 'decided_at' => now()]);
            }
            $invoice->vehicle?->log(EventType::Paid, $by, ['label' => $invoice->label(), 'amount' => $amount, 'left' => $invoice->fresh()->remaining()]);
            // Реестр: оплата — в ленте каждой его ТС, её долей.
            if ($invoice->isRegistry()) {
                $fresh = $invoice->fresh('charges');
                foreach ($fresh->registryVehicles() as $v) {
                    $share = Ledger::shareOf($fresh, $v->id);
                    $part = $fresh->total > 0 ? $amount * $share['total'] / $fresh->total : 0;
                    $v->log(EventType::Paid, $by, ['label' => 'реестр '.$invoice->label(), 'amount' => round($part, 2), 'left' => $share['remaining']]);
                }
            }

            return [$payment, $numbered];
        });
        [$payment] = $payment;
        // Наличные вместо счёта-договора легли на другой счёт (`IssueFeeContract::forCash`) — дальше о нём.
        if ($payment->invoice_id !== $invoice->id) {
            $invoice = Invoice::withoutGlobalScope('demo')->findOrFail($payment->invoice_id);
        }
        PaymentRecorded::dispatch($invoice->fresh(), $by);
        // Просили оплатить (`Chats\Needs`) — счёт оплачен, и других неоплаченных счетов у сделки нет: в чат «Оплата получена».
        // По ссылке — только отметка: о каждой такой оплате пишет `Chats\Listeners\AnswerPaidLink`.
        $fresh = $invoice->fresh('deal');
        if ($fresh->state === InvoiceState::Paid && $fresh->deal
            && ! $fresh->deal->issuedInvoices()->where('state', InvoiceState::Issued)->exists()) {
            \App\Chats\Needs::done($fresh->deal, \App\Chats\Needs::PAY, $by,
                // Счёт-договор: «Оплата получена» и акт шлёт `Chats\Listeners\SendFeeAct`.
                $source === PaymentSource::Acquiring || $fresh->isFeeContract() ? null : 'Оплата получена: '.Money::rub($fresh->paid));
        }

        return $payment;
    }
}
