<?php

namespace App\Billing\Receipts\Listeners;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use App\Billing\Events\PaymentConfirmed;
use App\Billing\Events\PaymentVoided;
use App\Billing\Receipts\Actions\Fiscalize;
use App\Billing\Receipts\Receipt;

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
            $this->fiscalize->refund($payment);

            return;
        }
        $tx = Transaction::where('payment_id', $payment->id)->first();
        // Строку уже взяла попытка по ссылке (счёт был закрыт — переплата, чек пробит по попытке): второй чек на те же деньги не нужен.
        $sold = $tx && Receipt::where('operation', Receipt::SELL)->whereIn('attempt_id', AcquiringPayment::where('payout_tx_id', $tx->id)->select('id'))->exists();
        if ($tx && ! $sold && SbpLink::matches($tx)) {
            $this->fiscalize->sell($payment, $payment->amount);
        }
    }
}
