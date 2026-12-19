<?php

namespace App\Offers\Actions;

use App\Notifications\ExclusiveEndingNotice;
use App\Offers\BidState;
use App\Offers\Estimate;
use App\Offers\OfferState;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Напоминание за сутки до конца «только вам» (`ExclusiveEndingNotice`; 19.12.2026, владелец: «с напоминанием везде, чтобы точно не
 * забыл»). Шаг `offers:tick`: эксклюзив за оценку кончается в ближайшие сутки, машина в продаже, а подтверждения от него нет — одно
 * напоминание (`offer_estimates.exclusive_reminded_at`). Короткий эксклюзив (сутки и меньше) — не раньше, чем через 12 часов после
 * выхода: иначе напоминание пришло бы следом за самим уведомлением о машине.
 */
final class RemindExclusiveEnding
{
    public const HOURS = 24;

    public const AFTER_PUBLISH = 12;

    public function __invoke(): int
    {
        $n = 0;
        Estimate::with(['offer', 'user'])->whereNull('withdrawn_at')->whereNull('exclusive_reminded_at')
            ->where('exclusive_until', '>', now())->where('exclusive_until', '<=', now()->addHours(self::HOURS))
            ->whereHas('offer', fn ($o) => $o->where('state', OfferState::Open)->where('published_at', '<=', now()->subHours(self::AFTER_PUBLISH)))
            ->lazyById()->each(function (Estimate $e) use (&$n) {
                try {
                    $e->forceFill(['exclusive_reminded_at' => now()])->save();
                    $bid = $e->offer->bids()->where('user_id', $e->user_id)->whereIn('state', [BidState::Active, BidState::Accepted])->exists();
                    if (! $bid && $e->user) {
                        $e->user->notify(new ExclusiveEndingNotice($e->offer, $e->exclusive_until));
                        $n++;
                    }
                } catch (Throwable $ex) {
                    Log::error('Напоминание об эксклюзиве не ушло', ['estimate' => $e->id, 'error' => $ex->getMessage()]);
                }
            });

        return $n;
    }
}
