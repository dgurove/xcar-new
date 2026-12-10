<?php

namespace App\Billing;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Номер счёта — сквозной в году у каждого продавца свой: ПРАЙМ и ИП — разные лица, у каждого свой журнал.
 * Год продавца блокируется advisory-lock'ом на время транзакции, чтобы два счёта не получили один номер.
 *
 * У счетов парковки ещё и номер документа «как раньше» (`code`, архив «СТОЯНКА», владелец 05.11.2026): день
 * выставления «ГГГГММДД» и порядковый за день у продавца — «20261201-01», второй за день «20261201-02» (до 10.12.2026 —
 * «ГГГГДДММ», как в архиве; владелец: «не 20260112, а 20261201»; выставленные раньше остаются как ушли). Этим номером
 * подписаны и счёт, и его акт; сквозной `number` остаётся внутренним (выписка, файлы старых счетов).
 *
 * У остальных счетов ПРАЙМ и Р.О.С. (сделки, подбор, разовые ссылки) — номер по дате, как у договоров (`dated`, 04.12.2026):
 * «ГГГГММДД-NN», очередь дня одна на обоих продавцов.
 */
final class Numbering
{
    private const LOCKS = ['prime' => 7_000_000, 'park' => 7_100_000, 'ros' => 7_200_000];

    public static function next(Seller $seller, int $year): int
    {
        DB::statement('select pg_advisory_xact_lock(?)', [self::LOCKS[$seller->value] + $year]);

        return (int) DB::table('billing_invoices')->where('seller', $seller->value)->where('year', $year)->max('number') + 1;
    }

    /**
     * Номер счёта сделки — когда его отправили менеджеру (`Offers\Actions\ShowToManager`, 16.11.2026, владелец: «счёт тоже должен
     * номер получать только тогда, когда он отправлен, а не когда сформирован») или когда по нему пришли настоящие деньги раньше
     * отправки (`RecordPayment`). Дата счёта — тот же день. Счёт без номера (перевыставили до отправки) номера не съедает.
     * Звать в транзакции под замком строки счёта; true — номер выдан сейчас (PDF перерисовать).
     */
    public static function assign(Invoice $invoice): bool
    {
        // Комиссия ПРАЙМ без запрошенного счёта — не документ (`Invoice::isDocument`): номер на ссылку не тратится.
        if ($invoice->number || $invoice->direction !== 'issued' || $invoice->code || ! $invoice->isDocument()) {
            return false;
        }
        $year = (int) now()->format('Y');
        $invoice->forceFill(['year' => $year, 'number' => self::next($invoice->seller, $year), 'code' => self::dated($invoice->seller, (bool) $invoice->park),
            'issued_at' => now()->toDateString()])->save();

        return true;
    }

    /**
     * Номер счёта ПРАЙМ и Р.О.С. вне парковки — «ГГГГММДД-NN» (04.12.2026, владелец: «с праймом единая система — если 3 счёта по
     * прайму выставили в этот же день, то по росу не первый, а четвёртый»): день — по Москве, число дня — одним атомарным запросом
     * к `invoice_days` (как `Offers\ContractNumber`), очередь одна на обоих. Код уже занят документом парковки (у них тот же вид в
     * том же столбце) — следующее число. Сквозной `number` остаётся внутренним (уникальный индекс, выписка по старым номерам).
     * Парковка и другие продавцы — null.
     */
    public static function dated(Seller $seller, bool $park): ?string
    {
        if ($park || ! in_array($seller, [Seller::Prime, Seller::Ros], true)) {
            return null;
        }
        $day = now('Europe/Moscow');
        do {
            $n = (int) DB::selectOne('insert into invoice_days (day, last) values (?, 1) on conflict (day) do update set last = invoice_days.last + 1 returning last',
                [$day->toDateString()])->last;
            $code = $day->format('Ymd').'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        } while (DB::table('billing_invoices')->whereIn('seller', [Seller::Prime->value, Seller::Ros->value])->where('code', $code)->exists());

        return $code;
    }

    /** Счёт сделки менеджера ждёт номера до отправки ему; аукцион (без менеджера), парковка и прочие — номер сразу. */
    public static function deferred(bool $issued, bool $park, ?int $dealId): bool
    {
        return $issued && ! $park && $dealId && \App\Offers\Deal::whereKey($dealId)->whereNotNull('buyer_id')->exists();
    }

    /** Номер документа парковки за день; вызывать в той же транзакции после `next()` — замок года уже взят. */
    public static function code(Seller $seller, CarbonInterface $day): string
    {
        // Замок — тот же, что у `next` (год сейчас), а не год дня: номер 1-го января за декабрь иначе брал бы замки двух лет в
        // обратном порядке, чем `next` в той же транзакции (взаимная блокировка).
        DB::statement('select pg_advisory_xact_lock(?)', [self::LOCKS[$seller->value] + (int) now()->format('Y')]);
        $prefix = $day->format('Ymd').'-';
        // Только документы парковки: в том же столбце — номера счетов сделок того же вида (`dated`), их «-07» не должен сдвигать
        // документ парковки на «-08» (очереди разные); совпавший с ними код пропускается.
        // Номер акта, закреплённый сверкой (`ClosingText::reserve`, 10.12.2026), — тоже занят: им выйдет счёт этого документа.
        $last = collect([
            DB::table('billing_invoices')->where('seller', $seller->value)->where('park', true)->where('code', 'like', $prefix.'%')->max('code'),
            DB::table('billing_invoices')->where('seller', $seller->value)->where('park', true)->where('act_no', 'like', $prefix.'%')->max('act_no'),
            DB::table('billing_closing_texts')->where('group', 'like', '%:'.$seller->value)->where('act_no', 'like', $prefix.'%')->max('act_no'),
        ])->filter(fn ($c) => preg_match('/^\d{8}-\d{2}$/', (string) $c))->max();
        $n = (int) substr((string) $last, strlen($prefix)) + 1;
        while (DB::table('billing_invoices')->where('seller', $seller->value)->where('park', false)->where('code', $prefix.str_pad((string) $n, 2, '0', STR_PAD_LEFT))->exists()) {
            $n++;
        }

        return $prefix.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }
}
