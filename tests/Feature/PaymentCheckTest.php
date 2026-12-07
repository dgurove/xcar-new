<?php

namespace Tests\Feature;

use App\Billing\Actions\ClaimPayment;
use App\Billing\Actions\ConfirmPayment;
use App\Billing\Actions\IssueInvoice;
use App\Billing\ChargeKind;
use App\Billing\Party;
use App\Billing\Seller;
use App\Http\Middleware\TouchSeen;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\PaymentCheck;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Оплату проверяем мы (07.12.2026, владелец по 7806/046/03674/26: «должно быть чётко — проверяем оплату, и тут тоже проверка оплаты без
 * мусора»; `Offers\PaymentCheck`): менеджер сообщил об оплате счёта Р.О.С. с документом — ход наш, дело и вкладка «Проверить оплату»,
 * в шаге CRM — «Проверить оплату» с «Поступила», без «Поставщик подтвердил оплату»; у менеджера — «Проверяем оплату» без «Приложить ещё».
 */
class PaymentCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_ros_claim_with_document_is_our_check(): void
    {
        Storage::fake('private');
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '7806/046/03674/26', 'floor_price' => 1671000, 'asking_price' => 1910000,
            'bids_close_at' => now()->addDay(), 'prices_include_vat' => true]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $stage = fn (string $name) => Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
        app(EnterStage::class)($offer, $stage('Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1900000), $admin, scheme: DealScheme::Ros)->fresh();
        app(EnterStage::class)($offer->fresh(), $stage('Оплата счёта'));
        $invoice = app(IssueInvoice::class)(Party::forUser($manager), $admin, 'issued', ChargeKind::Sale, now()->addDays(14),
            lines: [['title' => 'Транспортное средство', 'price' => 1700000]], dealId: $deal->id, offerId: $offer->id, seller: Seller::Ros);
        $invoice->forceFill(['sent_at' => now()])->save();
        $this->assertNull(PaymentCheck::of($deal->fresh()));

        $payment = app(ClaimPayment::class)($invoice->fresh(), $manager, 1700000, now(), UploadedFile::fake()->image('slip.jpg'));
        $this->assertTrue($payment->fresh()->staffChecks());
        $this->assertSame($payment->id, PaymentCheck::of($deal->fresh())?->id);
        $position = $offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame('Оплата счёта', $position->stage->name);
        $todo = $position->todo();
        $this->assertSame('stage:Проверка оплаты', $todo['key']);
        $this->assertSame('check', DealTabs::of($position, $todo));

        $r0 = $this->withoutMiddleware(TouchSeen::class)->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->fresh()->number);
        $crm = $r0->assertOk()->getContent();
        $this->assertStringContainsString('Проверить оплату', $crm);
        $this->assertStringContainsString('Поступила', $crm);
        $this->assertStringNotContainsString('Поставщик подтвердил оплату', $crm);
        $this->assertStringNotContainsString('Оплатили наличными', $crm);

        $site = $this->withoutMiddleware(TouchSeen::class)->actingAs($manager)->get('http://xcar.localhost/deals/'.$deal->id)->assertOk()->getContent();
        $this->assertStringContainsString('Проверяем оплату', $site);
        $this->assertStringNotContainsString('Приложить ещё', $site);
        $this->assertNull($deal->fresh()->managerTask());

        app(ConfirmPayment::class)($payment->fresh(), $admin);
        $this->assertSame('Перевод поставщику', $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name);
        $this->assertNull(PaymentCheck::of($deal->fresh()));
    }
}
