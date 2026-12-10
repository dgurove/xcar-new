<?php

namespace App\Purchases;

use App\Offers\BidState;
use App\Purchases\Actions\CarryPrices;
use App\Support\Nav;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;

/**
 * Вводная новой закупки (10.12.2026, владелец: «при первом заходе красивой анимацией показать, что появился новый раздел оптовых
 * закупок, просим проставить ваши оценки», «важно, чтобы заметили», «минималистично, со вкусом»). Менеджеру на сайте один раз на
 * закупку: открыта, ему в ней что-то видно (`Nav` — та же вкладка «Закупка»), номер больше `users.purchase_intro`. Гаснет
 * любой кнопкой окна (`POST /purchases/{n}/intro`) и сама, когда он зашёл в закупку (`seen`).
 */
final class PurchaseIntro
{
    /** @return array{purchase: Purchase, total: int, left: int, carried: int, lots: list<Car>}|null */
    public static function for(?User $user): ?array
    {
        if (! $user || Surface::current() !== Surface::Site || ! $user->hasRole(Role::Manager) || $user->is_demo || ! $user->canSeePurchases()) {
            return null;
        }
        // Видел вводную самой новой открытой — дальше не считаем ничего (страница за страницей у всех менеджеров).
        $latest = once(fn () => Purchase::where('state', PurchaseState::Open)->max('number'));
        if (! $latest || ($user->purchase_intro ?? 0) >= $latest || ! (Nav::totals($user)['/purchases'] ?? null)) {
            return null;
        }
        $purchase = Purchase::currentFor($user);
        if (! $purchase || ($user->purchase_intro ?? 0) >= $purchase->number || ! $purchase->acceptsOffers()) {
            return null;
        }
        $hidden = Restriction::hiddenFor($user);
        $mine = fn ($q) => $q->where('user_id', $user->id)->whereIn('state', [BidState::Active, BidState::Accepted]);
        $visible = $purchase->carsOnSite()->getQuery()->notOfKind($hidden);
        $lotsTotal = (clone $visible)->count();
        $priced = (clone $visible)->whereHas('bids', $mine)->with(['bids' => $mine])->get(['id', 'car_id', 'purchase_id', 'created_at']);
        // Три кадра веером: машины с фото, сначала легковые (их больше всего у всех), по порядку файла.
        $lots = (clone $visible)->whereHas('media', fn ($m) => $m->where('collection_name', 'photos'))->with('media')
            ->orderByRaw("(select category from cars where cars.id = purchase_cars.car_id) = 'passenger' desc")->orderBy('ref')->limit(3)->get();

        return [
            'purchase' => $purchase, 'total' => $lotsTotal, 'left' => $lotsTotal - $priced->count(),
            'carried' => $priced->filter(fn (Car $c) => $c->bids->contains(fn ($b) => CarryPrices::carried($b, $c)))->count(),
            'lots' => $lots->all(),
        ];
    }

    public static function seen(?User $user, Purchase $purchase): void
    {
        if ($user && ($user->purchase_intro ?? 0) < $purchase->number) {
            $user->forceFill(['purchase_intro' => $purchase->number])->saveQuietly();
        }
    }
}
