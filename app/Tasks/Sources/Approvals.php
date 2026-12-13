<?php

namespace App\Tasks\Sources;

use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Tasks\Draft;
use App\Tasks\Kind;

/**
 * «Беру в работу» за менеджера, нажатое модератором, ждёт согласования (`Offers\TakeApprovals`) — задача тому, у кого спрашиваем
 * (`TakeApprovals::pinged`: «Согласует «Беру в работу» за менеджера», Андрей), срочная, полчаса.
 */
final class Approvals
{
    /** @param ?list<int> $offerIds @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $open = TakeApproval::open()->when($offerIds !== null, fn ($q) => $q->whereIn('offer_id', $offerIds ?: [0]))
            ->with(['deal.buyer', 'deal.offer', 'asker'])->get()->filter(fn (TakeApproval $a) => TakeApprovals::stillDue($a));
        if ($open->isEmpty()) {
            return [];
        }
        $who = TakeApprovals::pinged()->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $open->map(fn (TakeApproval $a) => new Draft(key: 'approve:'.$a->id, kind: Kind::TakeApprove,
            title: 'Согласовать «Беру в работу» за менеджера'.($a->deal?->buyer ? ': '.$a->deal->buyer->name : ''),
            offerId: $a->offer_id ?? $a->deal?->offer_id, dealId: $a->deal_id, vendorId: $a->deal?->offer?->vendor_id, since: $a->created_at,
            urgent: true, users: $who))->values()->all();
    }
}
