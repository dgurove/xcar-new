<?php

namespace App\Billing\Bank\Actions;

use App\Billing\Bank\CarMatch;
use App\Billing\Bank\Connection;
use App\Billing\Bank\SberApi;
use App\Billing\Bank\Transaction;
use App\Support\Nav;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Выписка за день → строки операций. Уже виденные (по id банка) не трогаются — и когда две загрузки
 * идут разом (расписание и «Загрузить сейчас»): вставка `createOrFirst` по уникальному id. Новые входящие
 * сразу пробуются в счёт. Возвращает новые непривязанные — о них скажут сотрудникам. null — банк ещё
 * готовит выписку. Сбой записывается в подключение и летит дальше.
 */
final class ImportStatement
{
    public function __construct(private SberApi $api, private MatchTransaction $match, private LinkTransaction $link, private SortUnmatched $sort, private ApplyRefund $refund) {}

    /**
     * @param  bool  $history  прошлое (`bank:history`): строки только для дат сделок — без счетов и оплат (`Transaction::HISTORY`),
     *                         до 01.06.2026 без машины не хранятся
     */
    public function __invoke(Connection $connection, Carbon $day, bool $history = false): ?Collection
    {
        try {
            $rows = $this->api->transactions($connection, $day);
            // История идёт ровно день за днём — банк не перегружаем.
            $history && usleep(300_000);
        } catch (Throwable $e) {
            $connection->update(['last_error' => mb_substr($e->getMessage(), 0, 500), 'failed_at' => $connection->failed_at ?? now()]);

            throw $e;
        }
        if ($rows === null) {
            return null;
        }
        $fresh = collect();
        $outs = [];
        foreach ($rows as $row) {
            $id = (string) ($row['uuid'] ?? $row['operationId'] ?? '');
            if ($id === '') {
                continue;
            }
            $in = ($row['direction'] ?? '') === 'CREDIT';
            $t = $row['rurTransfer'] ?? [];
            // Старое без машины не храним (14.11.2026, владелец: «то, что не сопоставится из старого до июня, можно не хранить»).
            // Машину ищем один раз — для решения хранить и для привязки.
            $hit = $history ? (CarMatch::of($row['paymentPurpose'] ?? null) ?? false) : null;
            if ($history && ! $hit && $day->lt(Carbon::parse(Transaction::HISTORY_KEEP_FROM))) {
                continue;
            }
            $tx = Transaction::createOrFirst(['external_id' => $id], [
                'account' => $connection->account,
                'booked_at' => Carbon::parse($row['operationDate'] ?? $row['documentDate'] ?? $day)->toDateString(),
                'direction' => $in ? 'in' : 'out', 'amount' => (float) data_get($row, 'amountRub.amount', data_get($row, 'amount.amount', 0)),
                'counterparty' => $in ? ($t['payerName'] ?? null) : ($t['payeeName'] ?? null),
                'counterparty_inn' => $in ? ($t['payerInn'] ?? null) : ($t['payeeInn'] ?? null),
                'counterparty_account' => $in ? ($t['payerAccount'] ?? null) : ($t['payeeAccount'] ?? null),
                'counterparty_bank' => $in ? ($t['payerBankName'] ?? null) : ($t['payeeBankName'] ?? null),
                'doc_number' => $row['number'] ?? null, 'purpose' => $row['paymentPurpose'] ?? null,
                'state' => $history ? Transaction::HISTORY : ($in ? Transaction::UNMATCHED : Transaction::OUTGOING), 'payload' => $row,
            ]);
            if (! $tx->wasRecentlyCreated) {
                continue;
            }
            if ($in && ! $history) {
                $tx = ($this->match)($tx);
            }
            // Машина по назначению — к её сделке, даты «Продано» / «Оплачено» (`LinkTransaction`).
            ($this->link)($tx, hit: $hit);
            $in || $history || $outs[] = $tx;
            // Не встало — само на место, где можно: «Нет в CRM», как прошлые этого ИНН (`SortUnmatched`, 18.11.2026).
            if ($in && ! $history && ($tx = ($this->sort)($tx->fresh()))->state === Transaction::UNMATCHED) {
                $fresh->push($tx);
            }
        }
        // Возвраты покупателям — после всего дня: поступление и его возврат бывают в одной выписке в любом порядке (29.12.2026).
        foreach ($outs as $out) {
            rescue(fn () => ($this->refund)($out->fresh()), report: true);
        }
        // История — сколько операций было за день у банка (пустые дни подряд — счёт ещё не открыт, `bank:history`).
        if ($history) {
            return collect($rows);
        }
        $connection->update(['synced_at' => now(), 'last_error' => null, 'failed_at' => null]);
        Nav::forgetStaffCounts();

        return $fresh;
    }
}
