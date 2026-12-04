<?php

namespace Tests\Feature;

use App\Billing\Actions\ClaimPayment;
use App\Billing\Actions\ConfirmPayment;
use App\Billing\Actions\IssueInvoice;
use App\Billing\Actions\RecordPayment;
use App\Billing\ChargeKind;
use App\Billing\Party;
use App\Billing\PaymentSource;
use App\Billing\PaymentState;
use App\Billing\Seller;
use App\Http\Cabinet\PayChoice;
use App\Notifications\MoneyNotice;
use App\Users\Role;
use App\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Кто подтверждает заявку менеджера об оплате (04.12.2026, владелец по Sitrak C7H: «Поступила / Не поступила» без документа —
 * «бред»; «у ПРАЙМ и Альфы этих кнопок не надо, только у Р.О.С.»). Молчаливо и дорого: сотрудник отметил деньги, которых не видел.
 */
class ClaimCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_ros_needs_document_prime_waits_for_statement_cash_is_checked(): void
    {
        Storage::fake('private');
        Notification::fake();
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Иван Орлов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $issue = fn (Seller $seller) => app(IssueInvoice::class)(Party::forUser($manager), $admin, 'issued', ChargeKind::Sale, now()->addDays(3),
            lines: [['title' => 'Транспортное средство', 'price' => 100000]], seller: $seller);
        $claim = app(ClaimPayment::class);

        // Р.О.С. без документа: проверить нечем, подтвердить нельзя.
        $ros = $issue(Seller::Ros);
        $p = $claim($ros, $manager, 100000, now());
        $this->assertFalse($p->fresh()->staffChecks());
        $this->assertSame('нет документа об оплате', $p->fresh()->staffWait());
        try {
            app(ConfirmPayment::class)($p->fresh(), $admin);
            $this->fail('без документа подтвердилось');
        } catch (ValidationException) {
        }
        $this->assertSame(PaymentState::Claimed, $p->fresh()->state);

        // Приложили документ — можно.
        $p->addMedia(UploadedFile::fake()->image('slip.jpg'))->toMediaCollection('slip');
        $this->assertTrue($p->fresh()->staffChecks());
        app(ConfirmPayment::class)($p->fresh(), $admin);

        // ПРАЙМ переводом — ждём выписку, даже с документом; наличными — проверяем мы.
        $prime = $issue(Seller::Prime);
        $bank = $claim($prime, $manager, 50000, now(), UploadedFile::fake()->image('slip.jpg'));
        $this->assertSame('ждём выписку', $bank->fresh()->staffWait());
        $cash = $claim($prime, $manager, 50000, now(), source: PaymentSource::Cash);
        $this->assertTrue($cash->fresh()->staffChecks());

        // Документ за менеджера из CRM (тот же день, владелец: «приложить и удалить, как договор»): к счёту без заявки — заявка на
        // остаток с документом; убрали — проверить снова нечем; менеджеру этих дверей нет.
        $ros3 = $issue(Seller::Ros);
        $ros3->forceFill(['shown_at' => now()])->save();
        $url = \App\Support\Surface::Crm->url('/work/money/invoices/'.$ros3->id.'/slip');
        $this->actingAs($manager)->post($url, ['pages' => [UploadedFile::fake()->image('slip.jpg')], 'name' => 'Документ об оплате'])->assertForbidden();
        $this->actingAs($admin)->post($url, ['pages' => [UploadedFile::fake()->image('slip.jpg', 900, 1200)], 'name' => 'Документ об оплате'])
            ->assertOk()->assertJson(['reload' => true]);
        $made = $ros3->claims()->sole();
        $this->assertSame(100000.0, $made->amount);
        $this->assertTrue($made->staffChecks());
        $this->actingAs($admin)->delete(\App\Support\Surface::Crm->url('/work/payments/'.$made->id.'/slip'))->assertRedirect();
        $this->assertSame('нет документа об оплате', $made->fresh()->staffWait());
        $this->actingAs($admin)->post($url, ['payment' => $made->id, 'pages' => [UploadedFile::fake()->image('slip.jpg', 900, 1200)], 'name' => 'Документ об оплате'])->assertOk();
        $this->assertSame(1, $ros3->claims()->count(), 'к той же заявке, новой нет');
        $this->assertTrue($made->fresh()->staffChecks());

        // Счёт оплатили другими оплатами (05.12.2026, Haval Jolion) — заявка «Оплатил» гаснет сама, тихо, и из заявок уходит.
        $ros4 = $issue(Seller::Ros);
        $hang = $claim($ros4, $manager, 100000, now());
        app(RecordPayment::class)($ros4, $admin, 40000, now(), PaymentSource::Cash);
        $this->assertNull($hang->fresh()->voided_at, 'счёт ещё не оплачен целиком');
        app(RecordPayment::class)($ros4, $admin, 60000, now());
        $this->assertNotNull($hang->fresh()->voided_at);
        $this->assertSame(0, $ros4->fresh()->claims()->count());
        Notification::assertNothingSentTo($manager, MoneyNotice::class);

        // Перевод на Р.О.С. без документа заявкой не принимается.
        $ros2 = $issue(Seller::Ros);
        $this->expectException(ValidationException::class);
        app(PayChoice::class)(Request::create('/', 'POST', ['way' => 'transfer']), $ros2, $manager);
    }
}
