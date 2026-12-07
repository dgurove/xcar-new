<?php

namespace App\Offers;

use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Payment;
use App\Support\Memo;
use App\Workflow\Track;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Оплату за ТС проверяем мы (07.12.2026, владелец по 7806/046/03674/26: «должно быть чётко — проверяем оплату, и тут тоже проверка
 * оплаты без мусора»; менеджер 04.12 сообщил об оплате Р.О.С. с документом, а шаг три дня писал «Ждём оплату», и никто не нажал
 * «Поступила»). Сделка на шаге оплаты, по её счёту за ТС заявки, что проверяем мы (`Payment::staffChecks`: наличные, перевод на
 * Р.О.С. с документом), покрывают остаток — ход наш: дело «Проверить оплату» (`Position::todo`, вкладка «Проверить оплату»), в шаге
 * CRM — «Проверить оплату» (`x-route.path`), у менеджера — «Проверяем оплату» (`Deal::managerTask`, «Деньги»).
 * Перевод на ПРАЙМ не наш: его подтверждает выписка.
 */
final class PaymentCheck
{
    /** Над сделкой `d`: шаг оплаты и заявки нашей проверки покрывают остаток счёта за ТС. */
    private const CORE_SQL = "d.closed_at is null and exists (select 1 from offer_positions pp where pp.offer_id = d.offer_id and pp.track = 'sale'
            and exists (select 1 from workflow_exits x where x.stage_id = pp.stage_id and x.actor = 'manager'
                and (lower(x.label) like 'платёжное поручение%' or lower(x.label) like 'оплатил, документ%')))
        and exists (select 1 from billing_invoices si where si.deal_id = d.id and si.kind = 'sale' and si.direction = 'issued' and si.state = 'issued'
            and si.total > si.paid
            and (select coalesce(sum(cp.amount), 0) from billing_payments cp where cp.invoice_id = si.id and cp.state = 'claimed' and cp.voided_at is null
                and (cp.source = 'cash' or (si.seller = 'ros' and exists (select 1 from media m where m.model_type = 'App\\Billing\\Payment'
                    and m.model_id = cp.id and m.collection_name = 'slip')))) >= si.total - si.paid - 0.01)";

    /** Над `offer_positions`: позиция продажи, чья сделка ждёт нашей проверки оплаты (`Position::NEEDS_US_SQL`). */
    public const DUE_SQL = 'exists (select 1 from deals d where d.offer_id = offer_positions.offer_id and '.self::CORE_SQL.')';

    /** offer_id → когда сообщили об оплате (первая заявка). Одним запросом на список. @return Collection<int, Carbon> */
    public static function waiting(): Collection
    {
        $load = fn () => collect(DB::select("select d.offer_id, (select min(cp.created_at) from billing_payments cp join billing_invoices si on si.id = cp.invoice_id
                where si.deal_id = d.id and si.kind = 'sale' and cp.state = 'claimed' and cp.voided_at is null) as since
            from deals d where ".self::CORE_SQL))->mapWithKeys(fn ($r) => [(int) $r->offer_id => Carbon::parse($r->since ?? now())]);

        return Memo::fresh() ? $load() : once($load);
    }

    /**
     * Заявка этой сделки, что ждёт нашей проверки, — свежим запросом (шаг, «Деньги» менеджера): первая заявка по счёту за ТС, с
     * загруженным счётом. Нет — null.
     */
    public static function of(?Deal $deal): ?Payment
    {
        if (! $deal?->id || ! $deal->isActive() || ! $deal->offer?->position(Track::Sale)?->stage?->isPayStep()) {
            return null;
        }
        $invoice = $deal->invoices()->where('kind', ChargeKind::Sale)->where('state', InvoiceState::Issued)
            ->with('claims')->get()->first(fn (Invoice $i) => $i->remaining() > 0 && self::covers($i));

        return $invoice ? $invoice->claims->first(fn (Payment $p) => $p->setRelation('invoice', $invoice)->staffChecks()) : null;
    }

    /** Заявки нашей проверки покрывают остаток счёта. */
    private static function covers(Invoice $invoice): bool
    {
        $ours = $invoice->claims->filter(fn (Payment $p) => $p->setRelation('invoice', $invoice)->staffChecks());

        return $ours->isNotEmpty() && round((float) $ours->sum('amount'), 2) >= $invoice->remaining() - 0.01;
    }
}
