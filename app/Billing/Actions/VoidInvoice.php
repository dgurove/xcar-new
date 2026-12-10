<?php

namespace App\Billing\Actions;

use App\Billing\Charge;
use App\Billing\ChargeKind;
use App\Billing\Closing;
use App\Billing\Events\InvoiceVoided;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Billing\PaymentSource;
use App\Billing\StorageDays;
use App\Park\EventType;
use App\Park\Vehicle;
use App\Support\Nav;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Аннулировать счёт без оплат: начисления, сделанные до счёта, освобождаются; строки хранения и строки,
 * добавленные в самом счёте, гаснут вместе с ним (их никто не начислял отдельно); период снова не выставлен.
 */
final class VoidInvoice
{
    /**
     * @param  bool  $revising  исправление (`FixClosingDocument`): тот же период сразу выставляется заново, а «выставлено по»
     *                          у ТС с более поздним счётом оно вернёт само — счёт позже этому не мешает
     */
    public function __invoke(Invoice $invoice, ?User $by, ?string $reason = null, bool $revising = false): Invoice
    {
        Nav::forgetStaffCounts();
        $invoice = DB::transaction(function () use ($invoice, $by, $reason) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            // Зачёт удержанного вознаграждения — не деньги: гаснет вместе со счётом. Живые оплаты — отменить сначала.
            if ($invoice->payments()->whereNotIn('source', PaymentSource::soft())->exists()) {
                throw ValidationException::withMessages(['invoice' => 'По счёту есть оплаты, сначала нужно отменить их']);
            }
            Payment::where('invoice_id', $invoice->id)->whereNull('voided_at')->update(['voided_at' => now()]);
            $storage = $invoice->charges()->where('kind', ChargeKind::Storage)->orderBy('period_from')->get();
            Charge::where('invoice_id', $invoice->id)->where('kind', '!=', ChargeKind::Storage)->where('created_at', '<', $invoice->created_at)->update(['invoice_id' => null]);
            Charge::where('invoice_id', $invoice->id)->whereNull('voided_at')->update(['voided_at' => now(), 'void_reason' => $reason]);
            // Сутки его строк снова не выставлены (`StorageDays`, 30.11.2026) — ровно они: сентябрь можно снять и при живом
            // октябре, октябрь от этого не откроется (прежде «выставлено по» откатывалось датой, и октябрь выставили бы дважды).
            StorageDays::release($storage->pluck('id')->all());
            StorageDays::touch();
            foreach ($storage->whereNotNull('vehicle_id')->groupBy('vehicle_id') as $vehicleId => $rows) {
                $vehicle = Vehicle::whereKey($vehicleId)->first();
                if ($invoice->isRegistry()) {
                    $vehicle?->log(EventType::InvoiceVoided, $by, ['label' => 'реестр '.$invoice->label()]);
                }
            }
            $invoice->update(['state' => InvoiceState::Void, 'voided_at' => now(), 'void_reason' => $reason]);
            $invoice->vehicle?->log(EventType::InvoiceVoided, $by, ['label' => $invoice->label()]);

            return $invoice;
        });
        if ($invoice->park) {
            Closing::forgetPending();
        }
        InvoiceVoided::dispatch($invoice, $by);

        return $invoice;
    }
}
