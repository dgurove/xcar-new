<?php

namespace App\Tasks\Sources;

use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentState;
use App\Http\Admin\MoneyController;
use App\Support\Money as Rub;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * Задачи «Оплат» (13.12.2026) — то же, что число «Оплат» CRM (`MoneyController::todo`): оплату по ссылке пытались и не вышло —
 * позвонить (Алина); менеджер сообщил об оплате — проверить (Алина; по счёту за ТС это и так дело сделки — та же задача у того
 * же человека по машине не повторяется, `Sync`); выплаты за вывоз — тихо (Катя).
 */
final class Money
{
    /** @param ?list<int> $offerIds только эти машины @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $out = [];
        $scope = fn ($q) => $offerIds === null ? $q : $q->where(fn ($w) => $w
            ->whereIn('billing_invoices.deal_id', \App\Offers\Deal::whereIn('offer_id', $offerIds ?: [0])->select('id'))
            ->orWhereIn('billing_invoices.credit_deal_id', \App\Offers\Deal::whereIn('offer_id', $offerIds ?: [0])->select('id')));

        $failed = $scope(Invoice::crmMoney())->where('direction', 'issued')->where('state', InvoiceState::Issued)
            ->whereHas('payLinks', fn ($l) => $l->failed())->with(['deal.offer', 'creditDeal.offer', 'party'])->get();
        foreach ($failed as $invoice) {
            $deal = $invoice->deal ?? $invoice->creditDeal;
            $out[] = new Draft(key: 'money:'.$invoice->id.':failed', kind: Kind::LinkFailed,
                title: 'Оплата по ссылке не прошла: позвонить '.($invoice->party?->name ? $invoice->party->name : 'плательщику'),
                offerId: $deal?->offer_id, dealId: $deal?->id, vendorId: $deal?->offer?->vendor_id, since: $invoice->updated_at,
                action: ['label' => 'Открыть счёт', 'href' => '/work/money?peek='.$invoice->id, 'window' => 's'.$invoice->id]);
        }

        $claimed = Payment::where('state', PaymentState::Claimed)->whereNull('voided_at')
            ->whereHas('invoice', fn ($i) => $scope($i->crmMoney()))->with(['invoice.deal.offer', 'invoice.creditDeal.offer'])->get();
        foreach ($claimed as $payment) {
            // Проверяем не мы (ПРАЙМ — выписка, у Р.О.С. нет документа, `Payment::staffChecks`) — кнопок у заявки нет, и задачи нет
            // (22.12.2026).
            if (! $payment->staffChecks()) {
                continue;
            }
            $deal = $payment->invoice?->deal ?? $payment->invoice?->creditDeal;
            // Подбор принимает только тот, кому можно (`FeeTakers`): «Проверить оплату подбора», а не Алине, у которой кнопок нет.
            $out[] = new Draft(key: 'money:'.$payment->id.':claimed', kind: $payment->invoice?->kind === \App\Billing\ChargeKind::Selection ? Kind::FeeCheck : Kind::PayCheck,
                title: 'Проверить оплату '.Rub::rub((float) $payment->amount),
                offerId: $deal?->offer_id, dealId: $deal?->id, vendorId: $deal?->offer?->vendor_id, since: $payment->created_at,
                stepDue: $payment->created_at?->copy()->addDay(), action: $deal ? null : ['label' => 'Открыть', 'href' => '/work/money?peek='.$payment->invoice_id, 'window' => 's'.$payment->invoice_id]);
        }

        if ($offerIds === null) {
            $payouts = Invoice::crmMoney()->where('direction', 'owed')->whereIn('kind', MoneyController::PAYOUTS)->where('state', InvoiceState::Issued)
                ->with('party')->get();
            foreach ($payouts as $invoice) {
                $out[] = new Draft(key: 'money:'.$invoice->id.':payout', kind: Kind::ManagerPayout,
                    title: 'Оплатить вывоз'.($invoice->party?->name ? ': '.$invoice->party->name : '').' '.Rub::rub((float) $invoice->remaining()),
                    since: $invoice->created_at, action: ['label' => 'Открыть', 'href' => '/work/money?peek='.$invoice->id, 'window' => 's'.$invoice->id]);
            }
        }

        return $out;
    }
}
