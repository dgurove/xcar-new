<?php

namespace App\Offers\Actions;

use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Подтверждение за менеджера (05.10.2026, владелец: менеджер без интернета — админ вносит сам). Встаёт в список с
 * пометкой «внёс …», дальше его принимают обычным «Принять». В обход правил менеджера (решение владельца): и после
 * закрытия приёма, и ниже минимальной, и тому, кому предложение не показывали. Менеджеру ничего не шлём до принятия.
 *
 * С 08.12.2026 (владелец) вносят админ и модератор, принимает только админ; и «Себе» (`ours`, `Bid::isOurs`) — для покупателя
 * с ценой или в гараж, тогда `$manager` — кто внёс.
 */
final class PlaceBidFor
{
    public function __invoke(Offer $offer, User $manager, User $by, ?int $amount, BidKind $kind = BidKind::Buyer, ?string $comment = null, bool $ours = false): Bid
    {
        if (! $by->canEditDeals()) {
            throw ValidationException::withMessages(['amount' => 'Вносить подтверждения может администратор или модератор']);
        }
        if ($ours) {
            $manager = $by;
        } elseif (! $manager->canBid()) {
            throw ValidationException::withMessages(['manager_id' => 'Это не менеджер']);
        }

        return DB::transaction(function () use ($offer, $manager, $by, $amount, $kind, $comment, $ours) {
            $offer = Offer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            // И после приёма без подтверждений (`Offer::takesStaffEntries`, 13.12.2026): менеджер сказал устно — вносим, «Принять» в шаге.
            if (! $offer->takesStaffEntries()) {
                throw ValidationException::withMessages(['amount' => 'Предложение не в продаже']);
            }
            if ($kind === BidKind::Garage) {
                // «Себе» в гараж — «Взяли под себя»: можно у любой машины, как «Отдать → В гараж → Себе».
                if (! $ours && ! $offer->garageAllowedFor($manager)) {
                    throw ValidationException::withMessages(['amount' => 'Это ТС в гараж не берут']);
                }
                $amount = null;
            } elseif (! $amount) {
                throw ValidationException::withMessages(['amount' => 'Нужна цена']);
            }

            return PlaceBid::record($offer, $manager, $by, $amount, $comment, $kind, ours: $ours);
        });
    }
}
