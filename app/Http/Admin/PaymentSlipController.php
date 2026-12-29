<?php

namespace App\Http\Admin;

use App\Billing\Actions\AttachPaymentSlip;
use App\Billing\Invoice;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Media\PhotosPdf;
use Illuminate\Http\Request;

/**
 * Документ об оплате за менеджера в CRM (04.12.2026, владелец: «у сотрудников должна быть возможность приложить документ об
 * оплате за менеджера… прикладывание и удаление, как договор»): менеджер прислал его мимо сайта (в чат, в мессенджер) — сотрудник
 * прикладывает сам. Есть заявка «Оплатил» — к ней (второй раз — одним PDF); нет — заявка за него на остаток с этим документом
 * (`AttachPaymentSlip::put`, шаг идёт как от его «Оплатил»). «Убрать» — пока заявку не проверили. Ответ `x-ui.photo-pdf` — `{reload}`.
 */
final class PaymentSlipController
{
    public function store(Request $request, Invoice $invoice, PhotosPdf $photos, AttachPaymentSlip $attach)
    {
        MoneyController::guardDeal($invoice);
        $me = $request->user();
        $payment = $request->filled('payment')
            ? $invoice->claims()->whereKey((int) $request->input('payment'))->where('source', PaymentSource::Bank)->firstOrFail()
            : $invoice->claims()->where('source', PaymentSource::Bank)->reorder('id', 'desc')->first();
        $left = round($invoice->remaining() - $invoice->claimed(fresh: true), 2);
        if (! $payment && ! AttachPaymentSlip::opensFor($invoice)) {
            return response()->json(['message' => $left <= 0 ? 'Счёт уже оплачен' : 'Счёт ещё не отправлен менеджеру'], 422);
        }
        // Новая заявка двигает шаг оплаты — как у менеджера и у «за менеджера» шага, сначала город подписания (25.11.2026).
        $deal = $invoice->deal;
        if (! $payment && $deal?->offer && ($gap = $deal->signingCityGap($deal->offer->position(\App\Workflow\Track::Sale)?->stage))) {
            return response()->json(['message' => $gap], 422);
        }
        $doc = $photos->fromRequest($request, $invoice->deal?->offer?->title() ?? '');
        $made = $payment ? $attach->toPayment($payment, $me, $doc['file']) : $attach->put($invoice, $me, $doc['file']);
        session()->flash('toast', $made->wasRecentlyCreated ? 'Документ приложен, оплата ждёт проверки' : 'Документ об оплате приложен');

        return response()->json(['reload' => true, 'name' => $doc['name'], 'pages' => $doc['pages']]);
    }

    public function destroy(Request $request, Payment $payment, AttachPaymentSlip $attach)
    {
        MoneyController::guardDeal($payment->invoice);
        $attach->remove($payment, $request->user());

        return back()->with('toast', 'Документ об оплате убран');
    }
}
