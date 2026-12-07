<?php

namespace App\Http\Admin;

use App\Offers\Offer;
use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use Illuminate\Http\Request;

/**
 * Просьба модератора согласовать «Беру в работу» за менеджера (07.12.2026, `Offers\TakeApprovals`): «Согласовать» и «Не
 * согласовать» — админ, «Отозвать» — кто ведёт сделки. Решили раньше (в Telegram или другой админ) — словами.
 */
final class TakeApprovalController
{
    public function decide(Request $request, Offer $offer, TakeApproval $approval, string $decision)
    {
        abort_unless($approval->offer_id === $offer->id, 404);
        $back = back(fallback: "/offers/{$offer->number}");
        if ($decision === 'withdraw') {
            TakeApprovals::withdraw($approval, $request->user());

            return $back->with('toast', 'Просьбу отозвали');
        }
        abort_unless($request->user()->isAdmin(), 403);
        $done = TakeApprovals::decide($approval, $decision === 'approve', $request->user());

        return match (true) {
            ! $done => $back->with('toast', 'Уже решено'),
            $done->decision === TakeApproval::VOID => $back->with('toast', 'Уже не нужно: сделка ушла с этого шага'),
            $done->decision === TakeApproval::APPROVED => $back->with('toast', 'Согласовали: «'.$done->label().'» за менеджера'),
            default => $back->with('toast', 'Не согласовали'),
        };
    }
}
