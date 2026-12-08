<?php

namespace Tests\Feature;

use App\Billing\Actions\ClaimPayment;
use App\Billing\Actions\IssueInvoice;
use App\Billing\ChargeKind;
use App\Billing\FeeTakers;
use App\Billing\Party;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Billing\Seller;
use App\Offers\Responsibility;
use App\Offers\TabOwner;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Оплату подбора руками отмечают только владелец и «Принимает оплату подбора» (08.12.2026, владелец: «только Андрей и Дмитрий», «у Кати
 * тоже убрать»). Молчаливо и дорого: подбор отмечен оплаченным, а денег никто не видел.
 */
class FeeTakersTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owner_and_fee_taker_mark_selection_paid(): void
    {
        Notification::fake();
        $owner = User::create(['name' => 'Дмитрий Гуров', 'phone' => '79000000001', 'roles' => [Role::Admin, Role::Owner], 'approved_at' => now()]);
        $andrey = User::create(['name' => 'Андрей Кузнецов', 'phone' => '79000000003', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $katya = User::create(['name' => 'Екатерина Кузнецова', 'phone' => '79000000004', 'roles' => [Role::Admin, Role::Moderator, Role::Manager], 'approved_at' => now()]);
        $alina = User::create(['name' => 'Алина Ходасевич', 'phone' => '79000000005', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Иван Орлов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        TabOwner::create(['preset' => Responsibility::FEE_TAKER, 'user_id' => $andrey->id, 'scope' => 'all', 'notify' => false]);
        TabOwner::forget();

        $this->assertTrue(FeeTakers::allows($owner));
        $this->assertTrue(FeeTakers::allows($andrey));
        $this->assertFalse(FeeTakers::allows($katya));
        $this->assertFalse(FeeTakers::allows($alina));
        $this->assertSame('Оплату подбора отмечает Андрей Кузнецов', FeeTakers::why());

        $issue = fn (ChargeKind $kind) => app(IssueInvoice::class)(Party::forUser($manager), $owner, 'issued', $kind, now()->addDays(3),
            lines: [['title' => $kind === ChargeKind::Selection ? 'Услуги подбора' : 'Транспортное средство', 'price' => 50000]], seller: Seller::Prime);
        $fee = $issue(ChargeKind::Selection);
        $car = $issue(ChargeKind::Sale);

        // «Отдал наличными» за подбор: Катя «Поступила» нажать не может, Андрей — может.
        $claim = app(ClaimPayment::class)($fee, $manager, 50000, now(), source: PaymentSource::Cash);
        $confirm = Surface::Crm->url('/work/payments/'.$claim->id.'/confirm');
        $this->actingAs($katya)->post($confirm)->assertSessionHasErrors('payment');
        $this->actingAs($katya)->post(Surface::Crm->url('/work/payments/'.$claim->id.'/reject'))->assertSessionHasErrors('payment');
        $this->assertSame(PaymentState::Claimed, $claim->fresh()->state);
        $this->actingAs($andrey)->post($confirm)->assertSessionHasNoErrors();
        $this->assertSame(PaymentState::Confirmed, $claim->fresh()->state);

        // «Оплатил наличными…» у ссылки на подбор: Катя — нет; счёт за ТС — да; владелец — и подбор.
        $fee2 = $issue(ChargeKind::Selection);
        $pay = fn ($i) => Surface::Crm->url('/work/money/invoices/'.$i->id.'/payments');
        $this->actingAs($katya)->post($pay($fee2), ['amount' => 50000, 'source' => 'cash'])->assertSessionHasErrors('amount');
        $this->assertSame(0.0, (float) $fee2->fresh()->paid);
        $this->actingAs($katya)->post($pay($car), ['amount' => 50000, 'source' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(50000.0, (float) $car->fresh()->paid);
        $this->actingAs($owner)->post($pay($fee2), ['amount' => 50000, 'source' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(50000.0, (float) $fee2->fresh()->paid);
    }
}
