<?php

namespace App\Billing\Acquiring\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\SbpLink;
use App\Billing\Bank\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Строка выписки СБП-QR → чья это оплата по наклейке: ждущая попытка `sbp_link` ровно на сумму плательщика (зачислено плюс
 * комиссия Сбера из назначения, `SbpLink::gross`; копейки разводят
 * одинаковые), заведённая до времени операции (`SbpLink::paidAt`) и не раньше срока ожидания. Ровно одна — привязать (`payout_tx_id`) и
 * свести (`SettleAcquiring`: оплата счёта роботом, ссылка оплачена, чек кассой), строка выписки — `matched` с этой оплатой.
 * Нет или несколько — строка остаётся «без счёта», решит человек; привяжет руками — чек пробьёт `ReceiptForSbp`.
 */
final class ClaimSbpPayment
{
    public function __construct(private SbpLink $gateway, private SettleAcquiring $settle) {}

    public function __invoke(Transaction $tx): bool
    {
        if (! $this->gateway->configured() || ! SbpLink::matches($tx)) {
            return false;
        }
        $days = (int) config('xcar.sbp_link.days');
        $found = AcquiringPayment::where('provider', $this->gateway->name())->where('status', 'pending')->whereNull('payout_tx_id')
            ->where('amount', SbpLink::gross($tx))
            // Попытка заведена до оплаты (минута — на расхождение часов): оплата по наклейке до «Оплатить» — чужая.
            ->where('created_at', '<=', SbpLink::paidAt($tx)->addMinute())
            ->where('created_at', '>', $tx->booked_at->copy()->subDays($days)->startOfDay())
            ->limit(2)->get();
        if ($found->count() !== 1) {
            return false;
        }
        $attempt = DB::transaction(function () use ($tx, $found) {
            $free = Transaction::whereKey($tx->id)->lockForUpdate()->value('state') === Transaction::UNMATCHED
                && AcquiringPayment::whereKey($found->first()->id)->lockForUpdate()->whereNull('payout_tx_id')->update(['payout_tx_id' => $tx->id]);

            return $free ? $found->first()->fresh() : null;
        });
        if (! $attempt) {
            return false;
        }
        $attempt = ($this->settle)($attempt);
        $tx->update($attempt->payment_id
            ? ['state' => Transaction::MATCHED, 'invoice_id' => $attempt->link->invoice_id, 'payment_id' => $attempt->payment_id, 'matched_by' => 'sbp', 'note' => 'СБП по ссылке', 'decided_at' => now()]
            : ['note' => 'СБП по ссылке, счёт уже был закрыт, это переплата']);

        return true;
    }
}
