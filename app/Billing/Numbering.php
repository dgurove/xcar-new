<?php

namespace App\Billing;

use App\Offers\DealNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Номер счёта — сквозной в году у каждого продавца свой (`number`): ПРАЙМ и ИП — разные лица, у каждого свой журнал. Год продавца
 * блокируется advisory-lock'ом на время транзакции, чтобы два счёта не получили один номер. Он внутренний (выписка, файлы старых
 * счетов).
 *
 * Номер документа — «ГГГГММДД-NN» (`code`) — с 10.12.2026 из единой базы (`DocNumbers`, владелец: «единая база номеров-счетов
 * для счетов, актов и договоров с железной очередью»): одна очередь дня на счета парковки, счета сделок ПРАЙМ и Р.О.С. и
 * договоры; счёт за ТС сделки — одним номером с договором (`Offers\DealNumber`); документ месяца страховой — на 1-е число на своём
 * месте (`ClosingText::reserve`). Номер акта — номер счёта. До того очереди были три (`code` парковки, `invoice_days`,
 * `contract_days`) и номер повторялся.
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
     * Какой сквозной номер получит счёт — без замка (черновик документа месяца, `Closing::draft`): черновик собирают и внутри
     * транзакций, и замок года там держался бы до конца, раньше замка единой базы (`DocNumbers`), — обратный порядок против
     * выставления (база, потом год) и взаимная блокировка.
     */
    public static function peek(Seller $seller, int $year): int
    {
        return (int) DB::table('billing_invoices')->where('seller', $seller->value)->where('year', $year)->max('number') + 1;
    }

    /**
     * Номер счёта сделки — когда его отправили менеджеру (`Offers\Actions\ShowToManager`, 16.11.2026, владелец: «счёт тоже должен
     * номер получать только тогда, когда он отправлен, а не когда сформирован») или когда по нему пришли настоящие деньги раньше
     * отправки (`RecordPayment`). Дата счёта — день номера (у счёта за ТС, взявшего номер договора, — день договора). Счёт без
     * номера (перевыставили до отправки) номера не съедает. Звать в транзакции под замком строки счёта; true — номер выдан сейчас.
     */
    public static function assign(Invoice $invoice): bool
    {
        // Комиссия ПРАЙМ без запрошенного счёта — не документ (`Invoice::isDocument`): номер на ссылку не тратится.
        if ($invoice->number || $invoice->direction !== 'issued' || $invoice->code || ! $invoice->isDocument()) {
            return false;
        }
        $year = (int) now()->format('Y');
        [$code, $day] = self::codeFor($invoice->seller, (bool) $invoice->park, $invoice->kind, $invoice->deal_id);
        $invoice->forceFill(['year' => $year, 'number' => self::next($invoice->seller, $year), 'code' => $code, 'issued_at' => $day->toDateString()]);
        // Срок оплаты счёта-договора — до конца его оферты; срок подбора уже идёт (или прошёл) — он и остаётся.
        $invoice->isFeeContract() && $invoice->due_at ??= $invoice->offerUntil();
        $invoice->save();
        DocNumbers::link($code, ['invoice_id' => $invoice->id, 'deal_id' => $invoice->deal_id]);

        return true;
    }

    /**
     * Номер нового документа и его день: счёт за ТС сделки — общий с договором (`DealNumber`), прочие — следующий в единой базе за
     * сегодня.
     *
     * @return array{0: string, 1: Carbon}
     */
    public static function codeFor(Seller $seller, bool $park, ChargeKind $kind, ?int $dealId): array
    {
        if (! $park && $kind === ChargeKind::Sale && $dealId) {
            return DealNumber::forInvoice($dealId, $seller);
        }

        return [DocNumbers::take(now(), $dealId ? 'deal' : 'invoice', ['seller' => $seller->value, 'deal_id' => $dealId]), now()->startOfDay()];
    }

    /** Счёт сделки менеджера ждёт номера до отправки ему; аукцион (без менеджера), парковка и прочие — номер сразу. */
    public static function deferred(bool $issued, bool $park, ?int $dealId): bool
    {
        return $issued && ! $park && $dealId && \App\Offers\Deal::whereKey($dealId)->whereNotNull('buyer_id')->exists();
    }
}
