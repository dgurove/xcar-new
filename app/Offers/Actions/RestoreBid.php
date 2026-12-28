<?php

namespace App\Offers\Actions;

use App\Offers\Bid;
use App\Offers\BidState;
use App\Offers\CounterState;
use App\Offers\Deal;
use App\Offers\Events\BidRestored;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Вернуть в резерв» у отклонённого подтверждения (28.12.2026, Андрей по Camry 2612256050: сделку отдали другому, и подтверждение
 * прежнего менеджера «отклонено» — обратно было никак, только вносить заново). Цена и закупочная — прежние, менеджеру тихо, как и
 * отказ. Нельзя: сам отказался от сделки, уже подтвердил снова, сделка сейчас его, «Себе», ТС уже не в продаже и не в сделке.
 */
final class RestoreBid
{
    public static function allows(Bid $bid, Offer $offer, ?User $by): bool
    {
        return (bool) $by?->canManageCrm() && $bid->state === BidState::Declined && ! $bid->isOurs() && $offer->takesStaffEntries()
            && (bool) $bid->user?->canBid()
            && ! Bid::where('offer_id', $offer->id)->where('user_id', $bid->user_id)->where('state', BidState::Active)->where('ours', false)->exists()
            && ! Deal::where('offer_id', $offer->id)->where('buyer_id', $bid->user_id)
                ->where(fn ($q) => $q->whereNull('closed_at')->orWhere(fn ($r) => $r->where('bid_id', $bid->id)->where('close_reason', 'refused')))->exists();
    }

    public function __invoke(Bid $bid, User $by): Bid
    {
        return DB::transaction(function () use ($bid, $by) {
            $offer = Offer::whereKey($bid->offer_id)->lockForUpdate()->firstOrFail();
            $bid = Bid::whereKey($bid->id)->lockForUpdate()->firstOrFail();
            if (! self::allows($bid, $offer, $by)) {
                throw ValidationException::withMessages(['state' => 'Это подтверждение уже не вернуть']);
            }
            // Наше контрпредложение без ответа погасло с отказом — вместе с подтверждением не возвращается.
            $counter = $bid->counter_state === CounterState::Pending ? ['counter_state' => null, 'counter_remind_at' => null] : [];
            $bid->update(['state' => BidState::Active, 'decided_at' => null, 'decided_by' => null] + $counter);
            $offer->log(OfferEventType::BidDeclined, $by, ['bid_id' => $bid->id, 'restored' => true, 'amount' => $bid->amount, 'manager' => $bid->user->name]);
            DB::afterCommit(fn () => BidRestored::dispatch($bid->fresh(), $by));

            return $bid;
        });
    }
}
