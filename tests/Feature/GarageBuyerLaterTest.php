<?php

namespace Tests\Feature;

use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\GaragePayer;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\BidKind;
use App\Offers\Deal;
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
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Гараж менеджеру — покупатель и цена потом (03.12.2026, владелец по Camry 2611304926: окно «Принять» ставило «Платит поставщику:
 * Мы» само, и ни цену, ни покупателя ввести было негде). Плательщика не выбирают: менеджеру — `buyer_later`, доли и счетов нет,
 * цену вводят CRM и менеджер, вознаграждение — руками; ошибочные «платим мы» переводит команда. Ошибка молчалива и дорога: чужая
 * ветка маршрута, лишний счёт менеджеру.
 */
class GarageBuyerLaterTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    private const SITE = 'http://xcar.localhost';

    private User $admin;

    private User $manager;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Владислав', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->vendor = Vendor::create(['name' => 'АльфаСтрахование гараж']);
        app(ApplyPreset::class)($this->vendor->workflowOrNew(Track::Sale), Preset::Alfa);
    }

    private function garageDeal(): Deal
    {
        $offer = Offer::create(['vendor_id' => $this->vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'garage_allowed' => true, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $this->vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $bid = app(PlaceBid::class)($offer->fresh(), $this->manager, null, null, BidKind::Garage);

        // «Мы» с прежней формы не читается.
        return app(AcceptBid::class)($bid, $this->admin, payer: GaragePayer::Us);
    }

    public function test_manager_garage_names_price_later_without_share(): void
    {
        $deal = $this->garageDeal();
        $offer = $deal->offer;
        $this->assertSame(GaragePayer::Manager, $deal->garage_payer);
        $this->assertTrue($deal->buyerLater());
        $this->assertTrue($deal->namesBuyer());
        $this->assertFalse($deal->isGarageManager());
        $this->assertNull($deal->share);
        $this->assertNull($deal->commission);
        app(SyncDealInvoices::class)($deal->fresh(), $this->admin);
        $this->assertSame(0, $deal->fresh()->issuedInvoices()->count(), 'ни доли, ни счёта за машину');
        $this->assertSame(CarState::Waiting, Car::where('offer_id', $offer->id)->firstOrFail()->state);

        // В окне «Принять» и «Передать…» вопроса «Платит поставщику» нет.
        $page = $this->actingAs($this->admin)->get(self::CRM.'/offers/'.$offer->number)->assertOk()->getContent();
        $this->assertStringNotContainsString('Платит поставщику', $page);
        // «Продажа»: цены нет — «Указать», а не красное «не указана».
        $this->assertStringContainsString('Указать', $page);

        // Менеджер называет цену из гаража, пока машина ещё «Ждёт машину»: цена сделки, без вознаграждения, машина не «Продана».
        $this->actingAs($this->manager)->put(self::SITE.'/garage/cars/'.$offer->number.'/sale-price', ['sale_price' => '1 500 000'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $deal->refresh();
        $this->assertSame(1500000, $deal->amount);
        $this->assertNull($deal->commission);
        $this->assertNull($deal->suggestedCommission());
        $this->assertTrue($deal->rewardPending(), 'вознаграждение — руками, «Назначить вознаграждение»');
        $this->assertFalse(Car::where('offer_id', $offer->id)->firstOrFail()->isSold());

        // CRM правит цену той же шторкой «Цена и вознаграждение», вознаграждение — руками.
        $this->actingAs($this->admin)->put(self::CRM.'/work/deals/'.$deal->id.'/money', ['amount' => '1 450 000', 'commission' => '30 000'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $deal->refresh();
        $this->assertSame(1450000, $deal->amount);
        $this->assertSame(30000, $deal->commission);
        // Деньги — как у обычной сделки этой схемы: подбор по ссылке там, где он у схемы есть.
        $this->assertSame($deal->schemeOf()->paysSelection(), $deal->paysSelection());
        $this->assertFalse($deal->rewardPending());
        $this->assertFalse(Car::where('offer_id', $offer->id)->firstOrFail()->isSold());
    }

    public function test_same_holder_keeps_legacy_manager_payer_and_share(): void
    {
        // Прежняя «платит менеджер» с долей: тому же менеджеру меняют только вывоз — плательщик и доля прежние (владелец: «где выбрано
        // „платит менеджер“, пусть платит менеджер»). Другому — уже «покупатель потом», без доли, и это в «Истории».
        $deal = $this->garageDeal();
        $deal->forceFill(['buyer_later' => false, 'share' => 40000])->save();
        $car = Car::where('offer_id', $deal->offer_id)->firstOrFail();
        app(\App\Garage\Actions\HandOverGarage::class)($car, $this->manager, null, $this->admin, carry: ['pickup' => 'logistics', 'where' => 'owner', 'at' => null]);
        $deal->refresh();
        $this->assertSame(GaragePayer::Manager, $deal->garage_payer);
        $this->assertFalse($deal->buyerLater());
        $this->assertSame(40000, $deal->share);

        $other = User::create(['name' => 'Евгений', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        app(\App\Garage\Actions\HandOverGarage::class)($car->fresh(), $other, null, $this->admin);
        $deal->refresh();
        $this->assertTrue($deal->buyerLater());
        $this->assertNull($deal->share);
    }

    public function test_command_converts_wrong_us_deals_and_lists_paid_ones(): void
    {
        $wrong = $this->garageDeal();
        $wrong->forceFill(['garage_payer' => GaragePayer::Us, 'buyer_later' => false, 'share' => 40000])->save();
        $paid = $this->garageDeal();
        $paid->forceFill(['garage_payer' => GaragePayer::Us, 'buyer_later' => false, 'supplier_paid_at' => now()])->save();

        $this->artisan('deals:garage-buyer-later')->expectsOutputToContain('переведу')
            ->expectsOutputToContain('разобрать руками (поставщику уже платили)')->assertSuccessful();
        $this->assertSame(GaragePayer::Us, $wrong->fresh()->garage_payer, 'без --apply не пишет');

        $this->artisan('deals:garage-buyer-later', ['--apply' => true, '--by' => $this->admin->id])->assertSuccessful();
        $this->assertSame(GaragePayer::Manager, $wrong->fresh()->garage_payer);
        $this->assertTrue($wrong->fresh()->buyerLater());
        $this->assertNull($wrong->fresh()->share);
        $this->assertSame(GaragePayer::Us, $paid->fresh()->garage_payer, 'где платили — руками');
        // Повтор ничего не находит.
        $this->artisan('deals:garage-buyer-later')->doesntExpectOutputToContain('переведу')->assertSuccessful();
    }
}
