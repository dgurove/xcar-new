<?php

namespace App\Billing\Bank\Actions;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Gateways;
use App\Billing\Bank\Transaction;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Перечисление НКО «ЮМани» (или Сбера по СБП и шлюзу эквайринга, `MatchTransaction::payoutProvider`; у шлюза СБП и карта
 * сверяются сначала порознь — `via`) на расчётный счёт — уже учтённые оплаты
 * по ссылкам этого провайдера, счёта оно не закрывает. Сбер комиссии в статусе не отдаёт: «дошло» по его оплате — сумма за
 * вычетом `xcar.sber_qr.fee` (`SberQr`).
 * ЮKassa платит следующим рабочим днём за вычетом комиссии, а реестра «что вошло в поручение» по API нет,
 * поэтому сверяем суммой: успешные оплаты без перечисления за неделю до поступления, по времени оплаты,
 * набираются по `income_amount` до ровно суммы поступления. Сошлось — `matched` и оплатам проставлено
 * поступление; нет (возврат вычли, оплату провели руками) — `unmatched`, решит человек, утренняя сводка его покажет.
 */
final class ReconcilePayout
{
    private const DAYS = 7;

    public function __construct(private Gateways $gateways) {}

    public function __invoke(Transaction $tx): Transaction
    {
        return DB::transaction(function () use ($tx) {
            $tx = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($tx->state === Transaction::MATCHED) {
                return $tx;
            }
            $provider = (string) MatchTransaction::payoutProvider($tx);
            $open = $this->open($tx->booked_at, $provider);
            // Шлюз Сбера может зачислять каждую оплату отдельно и в тот же день (как наклейка — через минуту): сначала ищем
            // ровно одну оплату, чья сумма «дошло» совпала с поступлением, — до копейки, комиссию Сбер округляет сам.
            $one = $provider === 'sber_ecom' ? $open->filter(fn (AcquiringPayment $a) => abs($a->income_amount - $tx->amount) < 0.015) : collect();
            if ($one->count() === 1) {
                $one->first()->update(['payout_tx_id' => $tx->id]);
                $tx->update(['state' => Transaction::MATCHED, 'note' => 'Эквайринг: оплата 1, комиссия '.Money::exact(round($one->first()->amount - $tx->amount, 2)), 'decided_at' => now()]);

                return $tx;
            }
            // Шлюз Сбера: СБП и карта (с SberPay) могут приходить разными поручениями — сначала по одному виду, потом вместе.
            $groups = $provider === 'sber_ecom'
                ? [$open->where('via', 'sbp')->values(), $open->where('via', 'card')->values(), $open]
                : [$open];
            foreach ($groups as $group) {
                if ($taken = self::prefix($group, $tx->amount)) {
                    AcquiringPayment::whereIn('id', $taken->pluck('id'))->update(['payout_tx_id' => $tx->id]);
                    $fee = round($taken->sum('amount') - $taken->sum('income_amount'), 2);
                    $tx->update(['state' => Transaction::MATCHED, 'note' => 'Эквайринг: оплат '.$taken->count().', комиссия '.Money::exact($fee), 'decided_at' => now()]);

                    return $tx;
                }
            }
            $expected = round($open->sum('income_amount'), 2);
            $tx->update(['state' => Transaction::UNMATCHED, 'note' => 'Эквайринг не сошёлся'.($expected > 0 ? ' на '.Money::exact(abs($expected - $tx->amount)) : ': оплат по ссылкам нет')]);

            return $tx;
        });
    }

    /** Первые по времени оплаты, чьё «дошло» в сумме ровно `$amount`; не сошлось — null. */
    private static function prefix(Collection $open, float $amount): ?Collection
    {
        $sum = 0.0;
        foreach ($open as $n => $attempt) {
            $sum = round($sum + $attempt->income_amount, 2);
            if (abs($sum - $amount) < 0.005) {
                return $open->take($n + 1);
            }
            if ($sum > $amount) {
                return null;
            }
        }

        return null;
    }

    /** Успешные оплаты, ещё не нашедшие своего перечисления, — по времени оплаты; комиссию без неё дочитываем у провайдера. */
    private function open(Carbon $booked, string $provider): Collection
    {
        // ЮKassa платит следующим рабочим днём — оплаты до дня поступления; шлюз Сбера — бывает и в тот же день.
        $until = $provider === 'sber_ecom' ? $booked->copy()->endOfDay() : $booked->copy()->startOfDay();

        return AcquiringPayment::where('provider', $provider)->where('status', 'succeeded')->whereNull('payout_tx_id')
            ->where('created_at', '>=', $booked->copy()->subDays(self::DAYS)->startOfDay())->where('created_at', '<', $until)
            ->get()
            ->each(function (AcquiringPayment $a) {
                if ($a->income_amount === null) {
                    try {
                        $a->update(['income_amount' => $this->gateways->for($a)->fetch($a->external_id)->income]);
                    } catch (Throwable) {
                        // Провайдер молчит — оплата пойдёт в сверку без комиссии и, скорее всего, не сойдётся: решит человек.
                    }
                }
            })
            ->filter(fn (AcquiringPayment $a) => $a->income_amount !== null)
            ->sortBy(fn (AcquiringPayment $a) => Carbon::parse(data_get($a->payload, 'captured_at') ?? $a->created_at)->getTimestamp())
            ->values();
    }

    /** Оплаты, что вошли в это перечисление, — для карточки поступления. */
    public static function payments(Transaction $tx): Collection
    {
        return AcquiringPayment::where('payout_tx_id', $tx->id)->with('link.invoice.party')->orderBy('created_at')->get();
    }
}
