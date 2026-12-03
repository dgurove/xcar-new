<?php

namespace App\Logistics\Actions;

use App\Logistics\Channel;
use App\Logistics\Events\TransportMoved;
use App\Logistics\Point;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\CarPlace;
use App\Offers\Offer;
use App\Users\User;
use App\Workflow\Actions\SetCarPlace;
use Illuminate\Support\Facades\DB;

/**
 * Менеджер забрал машину сам — «Автомобиль забрал» в своей сделке на xcar.ru или «Забрал» в гараже (17.10.2026, владелец:
 * «он сам вывозит через CRM либо вообще покупатель вывозит; в логистике не надо отображать»). Его задача (или без исполнителя)
 * закрывается «Привёз» к нему — в логистике её не видно (`Transport::scopeInLogistics`), машина «у менеджера»; у задачи, что
 * уже вёл логист или наши, исполнитель снимается — машина уехала без них. Из CRM «Забрал» за менеджера (30.11.2026) — то же.
 */
final class SelfPickup
{
    public function __construct(private SetCarPlace $place, private AssignExecutor $assign) {}

    public function __invoke(Offer $offer, User $manager, User $by): ?Transport
    {
        $t = Transport::openFor($offer);
        // ТС у нас на стоянке — забирают выдачей с парковки, а не «Забрал» (13.11.2026): машина ещё стоит у нас, вывоз не
        // закрываем и место не двигаем (кнопки «Забрал» при этом нет — `GarageView`, `Handover`).
        if (! $t || ! $t->isPickup() || $t->state->picked() || $offer->fresh('parkVehicle')->onPark()) {
            return $t;
        }
        // Вёл логист или наши — исполнитель снимается (ему «вывоз не нужен»), а задача закрывается «Забрал» менеджера, а не
        // отменой (30.11.2026, Sitrak 536849/2026: отмена не двигала ни место, ни гараж, ни шаг сделки — машина месяц числилась
        // у владельца, вывоз открылся снова).
        if ($t->channel !== null && $t->channel !== Channel::Manager) {
            $t = $this->assign->release($t, $by);
        }
        DB::transaction(function () use ($t, $manager, $offer, $by) {
            $t->update([
                'channel' => Channel::Manager, 'executor_id' => $manager->id, 'logist_id' => null, 'docs_by_cdek' => false,
                'state' => TransportState::Delivered, 'assigned_at' => $t->assigned_at ?? now(), 'picked_at' => now(), 'delivered_at' => now(),
                'destination' => Point::Keeper,
            ]);
            ($this->place)($offer, CarPlace::Keeper, $by);
        });
        TransportMoved::dispatch($t, $by, 'picked');
        TransportMoved::dispatch($t, $by, 'delivered');
        // Ход сделки в чате (03.12.2026, `ManagerSays`): шаг проходит мимо просьбы (`SyncHandover`), а это его действие.
        \App\Chats\ManagerSays::own($by) && \App\Chats\ManagerSays::post($offer, $by, 'Автомобиль забрал');

        return $t;
    }
}
