<?php

namespace App\Billing\Bank\Actions;

use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\VoidInvoice;
use App\Billing\Actions\VoidPayment;
use App\Billing\Bank\CarMatch;
use App\Billing\Bank\Transaction;
use App\Billing\PaymentSource;
use App\Billing\Receipts\Receipt;
use App\Billing\Robot;
use App\Offers\Actions\StampDealMoney;
use App\Offers\OfferEventType;
use App\Support\Money;
use App\Support\Nav;
use Illuminate\Support\Facades\DB;

/**
 * Возврат покупателю из выписки → его поступление (29.12.2026, владелец по 591387/2026: «разберись как так получилось что это две
 * разные суммы»). Покупатель заплатил 1 437 000 ₽, через три дня ему всё вернули двумя платежами, а ещё через неделю система
 * зачла те же 1 437 000 ₽ в новую сделку этой ТС: сделка числилась оплаченной, и сумму сделки поставили по ним.
 *
 * Узнаёт только наверняка: в назначении «возврат», получатель тот же, кто платил (счёт, иначе ФИО), та же ТС (VIN или сделка),
 * такое поступление одно и вернули не больше пришедшего. Сомнение — ничего не трогаем.
 * Вернули всё — оплата отменяется, разовый счёт зачёта аннулируется, строка больше не деньги за машину (`Transaction::REFUNDED`,
 * `scopeCarMoney`) и в другую сделку не встанет. Вернули часть — остаётся разница (`Transaction::net`).
 * Счета сделки пересчитывают штатные слушатели (`CreditDealOnManual` → `ApplyDealCredits`).
 */
final class ApplyRefund
{
    public function __construct(private VoidPayment $voidPayment, private VoidInvoice $voidInvoice, private RecordPayment $record, private MatchByVin $match, private StampDealMoney $stamp) {}

    /** Поступление, которое вернули этим списанием; null — не возврат покупателю или не наверняка. */
    public static function of(Transaction $out): ?Transaction
    {
        if ($out->isIncoming() || $out->refund_of_id || ! preg_match('/возврат/iu', (string) $out->purpose)) {
            return null;
        }
        $vins = CarMatch::vins($out->purpose);
        $name = MatchTransaction::nameKey($out->payerName());
        if (! $vins && ! $out->deal_id) {
            return null;
        }
        $found = Transaction::where('direction', 'in')->whereDate('booked_at', '<=', $out->booked_at)->where('amount', '>=', $out->amount)
            ->where(fn ($q) => $q->when($out->deal_id, fn ($w) => $w->orWhere('deal_id', $out->deal_id))
                ->when($vins, fn ($w) => $w->orWhereRaw('upper(purpose) like any (?)', ['{'.implode(',', array_map(fn ($v) => '%'.$v.'%', $vins)).'}'])))
            ->get()
            ->filter(fn (Transaction $in) => ($in->counterparty_account && $in->counterparty_account === $out->counterparty_account)
                || ($name !== '' && MatchTransaction::nameKey($in->payerName()) === $name))
            ->filter(fn (Transaction $in) => $in->net() + 0.005 >= $out->amount);

        return $found->count() === 1 ? $found->first() : null;
    }

    public function __invoke(Transaction $out): ?Transaction
    {
        $in = self::of($out);
        // Оплату с чеком кассы сами не отменяем: вместе с ней ушёл бы чек возврата, это решает человек.
        if (! $in || ($in->payment_id && Receipt::where('payment_id', $in->payment_id)->exists())) {
            return null;
        }
        $by = Robot::user();
        $in = DB::transaction(function () use ($out, $in, $by) {
            $in = Transaction::whereKey($in->id)->lockForUpdate()->firstOrFail();
            $was = $in->net();
            $out->update(['refund_of_id' => $in->id]);
            // Вернули в тот же день несколькими платежами (1 000 000 + 437 000) — разом, без промежуточного зачёта остатка.
            foreach (Transaction::where('direction', 'out')->whereNull('refund_of_id')->whereDate('booked_at', $out->booked_at)->orderBy('id')->get() as $more) {
                if (self::of($more)?->is($in)) {
                    $more->update(['refund_of_id' => $in->id]);
                }
            }
            $left = $in->net();
            $day = $out->booked_at->format('d.m.Y');
            $payment = $in->payment;
            $invoice = $in->invoice;
            $credit = false;
            if ($payment && ! $payment->voided_at) {
                ($this->voidPayment)($payment, $by, 'Вернули покупателю '.$day);
                $invoice = $invoice?->fresh();
                // Разовый счёт зачёта жил только этими деньгами: оплаты нет — счёта тоже.
                $credit = (bool) $invoice?->credit_deal_id && $invoice->paid <= 0;
                if ($credit) {
                    ($this->voidInvoice)($invoice, $by, 'Вернули покупателю '.$day);
                } elseif ($left > 0 && $invoice) {
                    $payment = ($this->record)($invoice, $by, $left, $in->booked_at, PaymentSource::Bank, $in->doc_number, 'из выписки, за вычетом возврата '.$day);
                }
                ($in->deal ?? $out->deal)?->offer->log(OfferEventType::Note, $by, ['text' => 'Покупателю вернули '.Money::rub($was - $left).' по выписке от '.$day]);
            }
            if ($left <= 0) {
                $in->update(['state' => Transaction::IGNORED, 'note' => Transaction::REFUNDED, 'invoice_id' => null, 'payment_id' => null, 'decided_by' => null, 'decided_at' => now()]);
            } elseif ($credit) {
                $in->update(['state' => Transaction::UNMATCHED, 'note' => null, 'invoice_id' => null, 'payment_id' => null, 'decided_at' => null]);
            } elseif ($payment && $in->payment_id) {
                $in->update(['payment_id' => $payment->id]);
            }

            return $in;
        });
        // Остаток после частичного возврата — снова зачётом в ту же сделку.
        if ($in->state === Transaction::UNMATCHED) {
            ($this->match)($in);
        }
        Nav::forgetStaffCounts();
        if ($deal = $in->deal ?? $out->deal) {
            ($this->stamp)($deal->fresh());
        }

        return $in->fresh();
    }
}
