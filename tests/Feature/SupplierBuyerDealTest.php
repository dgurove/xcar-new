<?php

namespace Tests\Feature;

use App\Billing\ChargeKind;
use App\Offers\CarPlace;
use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Сделка через поставщика (30.11.2026, владелец по 5303/2026: «даже если поставщик назвал своего покупателя, даже если отдали на
 * аукцион — всё через нас, как в сделке»; «формально менеджер — это Совком»; «сумма счёта равна сумме договора комиссии, никакого
 * вознаграждения и услуг подбора»). Молча и дорого: без сделки не было ни счёта ПРАЙМ, ни ДКП, ни оплаты поставщику.
 */
class SupplierBuyerDealTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_named_buyer_runs_the_deal_path(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 247000, 'asking_price' => 300000])->fresh(), $admin, Track::Sale)->fresh();
        $stage = fn (string $name) => Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
        app(EnterStage::class)($offer, $stage('Запрос покупателя у поставщика'), $admin);

        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/outside-buyer', [
            'via' => 'supplier', 'buyer_kind' => 'person', 'buyer_name' => 'Витив Андрей Петрович', 'buyer_phone' => '+7 900 111-22-33',
        ])->assertSessionHasNoErrors();

        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame('supplier', $deal->via);
        $this->assertNull($deal->buyer_id);
        $this->assertSame(247000, $deal->amount);
        $this->assertSame(0, (int) $deal->selectionBase());
        $this->assertSame('Витив Андрей Петрович', $deal->contract->buyer->party->name);
        $position = Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
        $this->assertSame('Забрать автомобиль', $position->stage->name);
        // Ход «менеджера» — поставщика.
        $this->assertSame(WaitsFor::Supplier, $position->waitsFor());

        // Ответ «менеджера» жмёт сотрудник: забрал покупатель.
        $picked = $position->stage->exitsFor(Actor::Staff, $deal)->first(fn ($x) => \App\Offers\Handover::picked($x) || mb_strtolower($x->label) === 'автомобиль передан');
        $this->assertNotNull($picked);
        app(TakeExit::class)($offer->fresh(), $picked, Actor::Staff, $admin);
        $this->assertSame(CarPlace::Buyer, $offer->fresh()->car_place);
        $position = $position->fresh('stage');
        $this->assertSame('Оплата счёта', $position->stage->name);
        $this->assertNotSame(WaitsFor::Manager, $position->waitsFor());

        // Паспорт внесли — встают счёт ПРАЙМ на сумму договора комиссии и ДКП, подбора нет.
        $party = $deal->fresh()->contract->buyer->party;
        $party->update(['birth_at' => '1980-01-01', 'passport' => '4519 391936', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-01-01', 'reg_address' => 'г. Волгоград']);
        app(\App\Offers\Actions\SyncDealInvoices::class)($deal->fresh(), $admin);
        $sale = $deal->fresh()->issuedInvoices()->where('kind', ChargeKind::Sale->value)->first();
        $this->assertNotNull($sale, 'счёт за ТС');
        $this->assertSame(247000.0, (float) $sale->total);
        $this->assertFalse($deal->fresh()->issuedInvoices()->where('kind', ChargeKind::Selection->value)->exists());

        // На странице — «Отправить поставщику», а не «менеджеру».
        $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk()->assertSee('Отправить поставщику');
    }

    public function test_auction_sale_is_the_same_deal(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 150000, 'asking_price' => 200000])->fresh(), $admin, Track::Sale)->fresh();

        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction/sold', [
            'buyer_kind' => 'company', 'buyer_name' => 'ООО «Ромашка»', 'buyer_inn' => '7707083893', 'sold_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame('auction', $deal->via);
        $this->assertNull($deal->auction_at);
        $this->assertSame(150000, $deal->amount);
        $this->assertSame('Забрать автомобиль', Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->first()->stage->name);
    }
}
