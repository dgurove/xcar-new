<?php

namespace Tests\Feature;

use App\Garage\Actions\UndoArrival;
use App\Garage\Car;
use App\Garage\CarState;
use App\Logistics\Actions\AssignExecutor;
use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\CarPlace;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Preset;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Вывоз в гараж (30.11.2026, Sitrak 536849/2026 Корабельникова): «Забрал» менеджера поверх логистики отменял вывоз и ничего не
 * отмечал — машина месяц числилась у владельца, гараж «Ждёт ТС», вывоз открылся снова пустым; в CRM «Забрал» за менеджера не было;
 * вывоз гаража без выбора уходил в логистику (владелец: «по умолчанию менеджер гаража, такой вопрос не стоит»).
 */
class GaragePickupCrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_garage_pickup_defaults_to_holder_and_staff_marks_picked(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Катя', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $roman = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $driver = User::create(['name' => 'Водитель', 'phone' => '79000000003', 'roles' => [Role::Driver], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 200000, 'asking_price' => 300000])->fresh(), $admin, Track::Sale)->fresh();
        // Отдали с «Логистика» — вывоз ждёт исполнителя; логист назначил водителя.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/give', [
            'to' => 'garage', 'whom' => 'manager', 'manager_id' => $roman->id, 'where' => 'owner', 'pickup' => 'us',
        ])->assertSessionHasNoErrors();
        $car = Car::where('offer_id', $offer->id)->firstOrFail();
        $t = Transport::openFor($offer->fresh());
        $this->assertNull($t->channel);
        app(AssignExecutor::class)($t, Channel::Staff, $driver, $admin);

        // Менеджер забрал сам — не отмена: вывоз закрыт его «Забрал», машина у него, гараж готовит.
        app(\App\Logistics\Actions\SelfPickup::class)($offer->fresh(), $roman, $roman);
        $t = $t->fresh();
        $this->assertSame(TransportState::Delivered, $t->state);
        $this->assertSame($roman->id, $t->executor_id);
        $this->assertSame(CarPlace::Keeper, $offer->fresh()->car_place);
        $this->assertSame(CarState::Repair, $car->fresh()->state);

        // «Ещё не вывезли» — вывоз снова, и забирает менеджер гаража, а не «ищем, кто вывезет».
        $t->update(['state' => TransportState::Cancelled, 'picked_at' => null]);
        app(UndoArrival::class)($car->fresh(), $admin);
        $t = Transport::openFor($offer->fresh());
        $this->assertSame(Channel::Manager, $t->channel);
        $this->assertSame($roman->id, $t->executor_id);

        // «Забрал» за менеджера из CRM.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/pickup/self')->assertSessionHasNoErrors();
        $this->assertSame(TransportState::Delivered, $t->fresh()->state);
        $this->assertSame(CarPlace::Keeper, $offer->fresh()->car_place);
        $this->assertSame(CarState::Repair, $car->fresh()->state);
    }
}
