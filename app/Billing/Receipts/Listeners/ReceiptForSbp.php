<?php

namespace App\Billing\Receipts\Listeners;

use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use App\Billing\Events\PaymentConfirmed;
use App\Billing\Events\PaymentVoided;
use App\Billing\Receipts\Actions\Fiscalize;

/**
 * Чек кассой по оплате, пришедшей строкой выписки СБП-QR, которую привязали к счёту без попытки по ссылке: руками в CRM
 * или выписка узнала счёт сама. Найденную по попытке пробивает `SettleAcquiring`. Отменили оплату с чеком — возврат прихода.
 */
final class ReceiptForSbp
{
    public function __construct(private Fiscalize $fiscalize) {}

    public function handle(PaymentConfirmed|PaymentVoided $e): void
    {
        $payment = $e->payment;
        if ($e instanceof PaymentVoided) {
            $this->fiscalize->refund($payment, $payment->amount);

            return;
        }
        $tx = Transaction::where('payment_id', $payment->id)->first();
        if ($tx && SbpLink::matches($tx)) {
            $this->fiscalize->sell($payment, $payment->amount);
        }
    }
}
