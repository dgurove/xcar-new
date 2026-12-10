<?php

namespace App\Purchases\Actions;

use App\Offers\Bid;
use App\Offers\BidKind;
use App\Offers\BidState;
use App\Purchases\Car;
use App\Purchases\Purchase;
use Illuminate\Support\Facades\DB;

/**
 * Цены менеджеров из прошлой закупки той же машины (10.12.2026, владелец: «те, которые менеджер уже оценил в первой закупке, во
 * второй отображать как уже оценённые»). Carcade выставляет непроданное снова: у лота новой закупки та же машина (`car_id`), что у
 * лота прежней. Живая цена человека там (последняя; выбранная — тоже, выбор был той закупки) встаёт его живой ценой здесь с
 * прежним временем: так она и узнаётся перенесённой (`Bid::carried`). Есть у человека здесь любая цена — не трогаем.
 */
final class CarryPrices
{
    /** @return int сколько цен перенесено */
    public function __invoke(Purchase $purchase): int
    {
        $carried = 0;
        $lots = $purchase->cars()->withoutGlobalScopes()->get(['id', 'car_id', 'purchase_id'])->keyBy('car_id');
        if ($lots->isEmpty()) {
            return 0;
        }
        $earlier = Purchase::where('number', '<', $purchase->number)->pluck('id');
        // Последняя живая цена каждого человека по каждой машине в прежних закупках — одним запросом.
        $prices = Bid::withoutGlobalScope(Bid::SALE)->select('bids.*', 'pc.car_id as lot_car_id')
            ->join('purchase_cars as pc', 'pc.id', '=', 'bids.purchase_car_id')
            ->whereIn('pc.purchase_id', $earlier)->whereIn('pc.car_id', $lots->keys())
            ->whereIn('bids.state', [BidState::Active, BidState::Accepted])
            ->orderByDesc('bids.created_at')->get()
            ->unique(fn (Bid $b) => $b->lot_car_id.':'.$b->user_id);
        $taken = Bid::withoutGlobalScope(Bid::SALE)->whereIn('purchase_car_id', $lots->pluck('id'))->get(['purchase_car_id', 'user_id'])
            ->map(fn (Bid $b) => $b->purchase_car_id.':'.$b->user_id)->flip();
        DB::transaction(function () use ($prices, $lots, $taken, &$carried) {
            foreach ($prices as $old) {
                $lot = $lots->get($old->lot_car_id);
                if (! $lot || $taken->has($lot->id.':'.$old->user_id)) {
                    continue;
                }
                $bid = new Bid(['purchase_car_id' => $lot->id, 'kind' => BidKind::Purchase, 'user_id' => $old->user_id, 'amount' => $old->amount, 'comment' => $old->comment]);
                $bid->forceFill(['placed_by' => $old->placed_by, 'created_at' => $old->created_at, 'updated_at' => now()])->save();
                $carried++;
            }
        });

        return $carried;
    }

    /** Цена перенесена из прошлой закупки: она старше своего лота. */
    public static function carried(Bid $bid, Car $lot): bool
    {
        return $bid->created_at && $lot->created_at && $bid->created_at->lt($lot->created_at);
    }
}
