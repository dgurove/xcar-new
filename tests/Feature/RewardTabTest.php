<?php

namespace Tests\Feature;

use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Назначить вознаграждение» (30.11.2026, владелец: «почему 591387/2026 и подобных нет во вкладке»): все сделки без вознаграждения,
 * где покупатель найден, на любом шаге — и в своей вкладке тоже; назначили — ушла.
 */
class RewardTabTest extends TestCase
{
    use RefreshDatabase;

    public function test_deal_without_reward_is_listed_on_any_step(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Владимир Ананьев', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1250000), $admin, null, scheme: DealScheme::Prime);
        $this->assertNull($deal->fresh()->commission);
        // Шаг — не оплата: прежде во вкладку не попадала.
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Подписанный договор')->firstOrFail());
        DealTabs::forget();

        $this->assertContains($offer->id, DealTabs::rewardIds());
        $this->assertNotSame('reward', DealTabs::map()[$offer->id][0] ?? null, 'в своей вкладке тоже');
        $this->actingAs($admin)->get('http://crm.xcar.localhost/offers?preset=reward')->assertOk()->assertSee('Назначить вознаграждение');

        $deal->fresh()->forceFill(['commission' => 50000])->save();
        DealTabs::forget();
        $this->assertNotContains($offer->id, DealTabs::rewardIds());
    }
}
