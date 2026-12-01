<?php

namespace App\Offers\Debts\Actions;

use App\Live\Publisher;
use App\Live\Topics;
use App\Offers\Debts\DebtFreeze;
use App\Offers\Debts\Freezes;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Support\Facades\DB;

/**
 * Снять заморозку руками (01.12.2026, владелец: «снять может либо менеджер, совершив действие, либо админ, но только тот, кто её
 * повесил»). Другому админу — 403, и кнопки у него нет (`DebtFreeze::liftableBy`).
 */
final class LiftFreeze
{
    public function __construct(private Publisher $publish) {}

    public function __invoke(DebtFreeze $freeze, User $by): void
    {
        DB::transaction(function () use ($freeze, $by) {
            $freeze = DebtFreeze::whereKey($freeze->id)->lockForUpdate()->firstOrFail();
            abort_unless($freeze->liftableBy($by), 403);
            $freeze->update(['lifted_at' => now(), 'lifted_by' => $by->id, 'lift_reason' => DebtFreeze::ADMIN]);
            $freeze->offer?->log(OfferEventType::Freeze, $by, ['do' => 'admin', 'manager' => $freeze->manager_id, 'task' => $freeze->task, 'freeze' => $freeze->id]);
            $manager = $freeze->manager_id;
            DB::afterCommit(fn () => rescue(fn () => $this->publish->refresh(Topics::user($manager), FreezeAccess::PATHS), report: false));
        });
        Freezes::forget();
    }
}
