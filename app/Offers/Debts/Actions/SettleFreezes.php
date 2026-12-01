<?php

namespace App\Offers\Debts\Actions;

use App\Billing\InvoiceState;
use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Debts\Debt;
use App\Offers\Debts\DebtFreeze;
use App\Offers\Debts\Freezes;
use App\Offers\Debts\ManagerDebts;
use App\Offers\OfferEventType;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Снять погашенные заморозки (01.12.2026, владелец: «сделал — заморозка должна моментально сниматься»): ждём уже не этого
 * (`ManagerDebts::settled`) — `done`, сделка закрыта — `closed`. Зовут: сделка сдвинулась или по ней пришли деньги
 * (`Listeners\SettleOnDealChange`, после коммита), запрос самого замороженного (`DebtFreezeGate`: после своего POST — сразу) и
 * раз в минуту в фоне (`tabs:index`).
 */
final class SettleFreezes
{
    public function __construct(private Publisher $publish) {}

    /** Сколько снято. */
    public function forDeal(int $dealId): int
    {
        return $this->run(fn (Builder $q) => $q->where('deal_id', $dealId));
    }

    public function forManager(int $managerId): int
    {
        return $this->run(fn (Builder $q) => $q->where('manager_id', $managerId));
    }

    /** Все открытые — подстраховка в фоне. */
    public function sweep(): int
    {
        return $this->run(fn (Builder $q) => $q);
    }

    private function run(callable $scope): int
    {
        $ids = $scope(DebtFreeze::open())->pluck('id');
        $lifted = 0;
        $managers = [];
        foreach ($ids as $id) {
            $done = DB::transaction(function () use ($id) {
                $freeze = DebtFreeze::open()->whereKey($id)->lockForUpdate()->with('deal')->first();
                // Счёт перевыставили — заморозка переезжает на новый (подбор — с новой суммой).
                $invoice = $freeze ? ManagerDebts::invoiceOf($freeze) : null;
                if ($invoice && 'inv:'.$invoice->id !== $freeze->anchor && $invoice->state !== InvoiceState::Void) {
                    $freeze->update(['anchor' => 'inv:'.$invoice->id] + ($freeze->key === Debt::FEE && $invoice->remaining() > 0
                        ? ['task' => 'Оплатить подбор '.Money::rub($invoice->remaining())] : []));
                }
                $reason = $freeze ? ManagerDebts::settled($freeze) : null;
                if (! $reason) {
                    return null;
                }
                $freeze->update(['lifted_at' => now(), 'lift_reason' => $reason]);
                $freeze->offer?->log(OfferEventType::Freeze, null, ['do' => $reason, 'manager' => $freeze->manager_id, 'task' => $freeze->task, 'freeze' => $freeze->id]);

                return $freeze->manager_id;
            });
            if ($done) {
                $lifted++;
                $managers[$done] = true;
            }
        }
        if ($lifted) {
            Freezes::forget();
            foreach (array_keys($managers) as $manager) {
                rescue(fn () => $this->publish->refresh(Topics::user($manager), FreezeAccess::PATHS), report: false);
            }
        }

        return $lifted;
    }
}
