<?php

namespace Tests\Feature;

use App\Garage\Actions\HandOverGarage;
use App\Garage\Car;
use App\Logistics\Actions\StepBack;
use App\Logistics\Channel;
use App\Logistics\Transport;
use App\Logistics\TransportState;
use App\Offers\Actions\AgreeDeal;
use App\Offers\CarPlace;
use App\Offers\Handover;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Actions\StepBack as RouteStepBack;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Менеджер сам» забрал по ошибке (30.11.2026, Лада 799234/2026): «Автомобиль забрал» в сделке закрыл вывоз сразу «Привёз»,
 * откат шага в сделке тут же нажимал его снова, в логистике отменить было нечем, а гараж передали другому — вывоз остался на
 * прежнем. Молчаливо и дорого: машина числится у менеджера, которой у него нет.
 */
class SelfPickupUndoTest extends TestCase
{
    use RefreshDatabase;

    public function test_self_pickup_rolls_back_from_deal_and_logistics_and_follows_holder(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Катя', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $roman = User::create(['name' => 'Роман Мирошников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $evgeny = User::create(['name' => 'Евгений Тужиков', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 200000, 'asking_price' => 300000])->fresh(), $admin, Track::Sale)->fresh();
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/give', [
            'to' => 'garage', 'whom' => 'manager', 'manager_id' => $roman->id, 'where' => 'owner', 'pickup' => 'manager',
        ])->assertSessionHasNoErrors();
        $car = Car::where('offer_id', $offer->id)->firstOrFail();
        app(AgreeDeal::class)($car->deal->fresh(), $admin);
        $t = Transport::openFor($offer->fresh());
        $this->assertSame(Channel::Manager, $t->channel);
        $this->assertSame($roman->id, $t->executor_id);
        // Своя машина — не «Вывезти» и не страница исполнителя (24.12.2026, Lada Vesta): «Забрал» у неё в сделке.
        $this->assertCount(0, \App\Http\Garage\CarController::pickups($roman, collect()));
        $this->get('http://logistics.xcar.localhost/trip/'.$t->trip_code)->assertRedirect($car->url());

        // Как у Лады: сделка стоит на «Забрать автомобиль».
        app(\App\Workflow\Actions\EnterStage::class)($offer->fresh(), \App\Workflow\Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)
            ->where('name', 'Забрать автомобиль')->firstOrFail(), $admin);
        $this->assertSame(TransportState::Assigned, $t->fresh()->state);

        $press = function () use ($offer, $admin) {
            $stage = Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage.exits')->firstOrFail()->stage;
            $this->assertTrue($stage->handsStep(), 'шаг получения: '.$stage->name);
            $exit = $stage->exits->first(fn ($e) => Handover::picked($e));
            app(TakeExit::class)($offer->fresh(), $exit, Actor::Manager, $admin);
        };
        $stageName = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail()->stage->name;

        // Нажали «Автомобиль забрал» — вывоз закрыт «Привёз», машина у менеджера.
        $press();
        $this->assertSame(TransportState::Delivered, $t->fresh()->state);
        $this->assertSame(CarPlace::Keeper, $offer->fresh()->car_place);
        $after = $stageName();

        // Откат в сделке: шаг сам не нажимается снова, вывоз снова «Назначен», машина у владельца.
        app(RouteStepBack::class)($offer->fresh(), Track::Sale, $admin);
        $this->assertNotSame($after, $stageName());
        $this->assertSame(TransportState::Assigned, $t->fresh()->state);
        $this->assertNull($t->fresh()->picked_at);
        $this->assertSame(CarPlace::Owner, $offer->fresh()->car_place);

        // Снова нажали — откат из логистики: и вывоз, и шаг сделки назад.
        $press();
        $this->assertSame(TransportState::Delivered, $t->fresh()->state);
        $this->assertSame('picked', StepBack::last($t->fresh()));
        $this->assertTrue(StepBack::allowed($t->fresh(), $admin, 'picked'));
        app(StepBack::class)($t->fresh(), $admin);
        $this->assertSame(TransportState::Assigned, $t->fresh()->state);
        $this->assertNotSame($after, $stageName());
        $this->assertSame(CarPlace::Owner, $offer->fresh()->car_place);

        // Гараж передали другому — забирает он.
        app(HandOverGarage::class)($car->fresh(), $evgeny, null, $admin);
        $this->assertSame($evgeny->id, $t->fresh()->executor_id);
        $this->assertSame(Channel::Manager, $t->fresh()->channel);
    }
}
