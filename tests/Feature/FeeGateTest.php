<?php

namespace Tests\Feature;

use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\ReturnForFee;
use App\Billing\ChargeKind;
use App\Billing\FeeState;
use App\Billing\PaymentSource;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\AgreeDeal;
use App\Offers\Actions\ChangeOfferState;
use App\Offers\Actions\MarkContractSigned;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\TabOwner;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Пока подбор не оплачен, сделка не закрывается ни одной дверью (25.12.2026, владелец по Logan 784R/046/02463/26: «Договор подписан»
 * закрыл сделку с долгом 57 000 ₽). Ошибка молчалива: закрытую никто не открывает, и подбор забывают.
 */
class FeeGateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    /** Сделка на последнем шаге маршрута перед закрытием; `$fee` — вознаграждение сверх разницы. */
    private function deal(Preset $preset, string $last, DealScheme $scheme = DealScheme::Insurer, int $price = 1200000, int $fee = 50000): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Поставщик']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), $preset);
        $flow = $vendor->fresh()->workflow(Track::Sale);
        $this->assertSame([], $flow->problems());
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => $price, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, $this->stage($flow->id, 'Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, $price), $this->admin, $fee, scheme: $scheme, ownerPrice: 900000);
        app(AgreeDeal::class)($deal->fresh(), $this->admin);
        app(EnterStage::class)($offer->fresh(), $this->stage($flow->id, $last), $this->admin);

        return $deal->fresh();
    }

    private function stage(int $flow, string $name): Stage
    {
        return Stage::where('workflow_id', $flow)->where('name', $name)->firstOrFail();
    }

    /** Нажать исход, что закрывает сделку. */
    private function close(Deal $deal): Deal
    {
        $offer = $deal->offer->fresh();
        // «Оригиналы» без документов проходят сами — закрытие уже нажато.
        if (in_array($offer->stage()->name, ['Оплата подбора', 'Сделка закрыта'], true)) {
            return $deal->fresh();
        }
        $exit = $offer->stage()->exits->first(fn ($e) => Deal::closes($e) && $e->fits($deal));
        app(TakeExit::class)($offer, $exit, $exit->actor, $this->admin);

        return $deal->fresh();
    }

    private function stands(Deal $deal, string $stage): void
    {
        $this->assertSame($stage, $deal->offer->fresh()->stage()->name);
        $this->assertSame($stage === 'Сделка закрыта' ? DealState::Done : DealState::Active, $deal->fresh()->state);
    }

    private function pay(Deal $deal, ChargeKind $kind): void
    {
        $bill = $deal->issuedInvoices()->where('kind', $kind)->get()->first(fn ($i) => $i->remaining() > 0);
        app(RecordPayment::class)($bill, $this->admin, $bill->remaining(), now(), PaymentSource::Bank);
    }

    public static function routes(): array
    {
        return ['Альфа' => [Preset::Alfa, 'Подписание'], 'Каркаде' => [Preset::Stock, 'Забрать у поставщика'],
            'Совкомбанк' => [Preset::Sovcombank, 'Оригиналы'], 'Т' => [Preset::TBank, 'Подписанный договор']];
    }

    #[DataProvider('routes')]
    public function test_unpaid_fee_holds_and_payment_closes(Preset $preset, string $last): void
    {
        $deal = $this->deal($preset, $last);
        $this->assertContains($deal->fee_state, FeeState::OWED);
        if ($preset === Preset::TBank) {
            $exit = $deal->offer->stage()->exits->first(fn ($e) => $e->to?->name === 'Оплата подбора');
            app(TakeExit::class)($deal->offer->fresh(), $exit, $exit->actor, $this->admin);
        } else {
            $this->close($deal);
        }
        $this->stands($deal, 'Оплата подбора');

        $this->pay($deal, ChargeKind::Selection);
        $this->stands($deal, 'Сделка закрыта');
    }

    #[DataProvider('routes')]
    public function test_paid_before_closes_at_once(Preset $preset, string $last): void
    {
        $deal = $this->deal($preset, $last);
        $this->pay($deal, ChargeKind::Selection);
        if ($preset !== Preset::TBank) {
            $this->close($deal);
        } else {
            app(MarkContractSigned::class)($deal, $this->admin);
        }
        $this->stands($deal, 'Сделка закрыта');
    }

    public function test_every_door_holds(): void
    {
        $deal = $this->deal(Preset::Alfa, 'Подписание');
        try {
            app(ChangeOfferState::class)($deal->offer->fresh(), OfferState::Delivered, $this->admin, followRoute: false);
            $this->fail('закрылась мимо маршрута');
        } catch (ValidationException) {
        }
        app(MarkContractSigned::class)($deal->fresh(), $this->admin);
        $this->stands($deal, 'Оплата подбора');

        // «Оплата получена» без денег: ни кнопкой не принимающего, ни мимо кнопки.
        $offer = $deal->offer->fresh();
        app(EnterStage::class)($offer, $this->stage($offer->stage()->workflow_id, 'Проверка оплаты подбора'), $this->admin);
        $exit = $offer->fresh()->stage()->exits->firstWhere('label', 'Оплата получена');
        $url = Surface::Crm->url("/offers/{$offer->number}/exit/{$exit->id}");
        $this->actingAs($this->admin)->post($url)->assertSessionHasErrors('exit');
        $this->stands($deal, 'Проверка оплаты подбора');

        // Принимающий подбор — оплата записана в счёт, сделка закрыта.
        TabOwner::create(['preset' => \App\Offers\Responsibility::FEE_TAKER, 'user_id' => $this->admin->id, 'scope' => 'all', 'notify' => false]);
        TabOwner::forget();
        $this->actingAs($this->admin)->post($url)->assertSessionHasNoErrors();
        $this->assertSame(FeeState::PAID, $deal->fresh()->fee_state);
        $this->stands($deal, 'Сделка закрыта');
    }

    /** Оплатили только ТС — подбор всё ещё держит. */
    public function test_car_payment_does_not_close(): void
    {
        $deal = $this->deal(Preset::Alfa, 'Подписание');
        $this->close($deal);
        $deal->fresh()->forceFill(['paid_in_at' => now(), 'dates_by_hand' => ['paid_in_at']])->save();
        app(\App\Offers\Actions\MoneyIn::class)($deal->fresh()->setRelation('offer', $deal->offer->fresh()), $this->admin);

        $this->stands($deal, 'Оплата подбора');
    }

    /** Подбора нет (вся разница — вознаграждение) — закрывается сразу. */
    public function test_zero_fee_closes(): void
    {
        $deal = $this->deal(Preset::Alfa, 'Подписание', price: 950000, fee: 50000);
        $this->assertSame(FeeState::ZERO, $deal->fee_state);
        $this->stands($this->close($deal), 'Сделка закрыта');
    }

    /** Закрытая с долгом (до 25.12) — возвращается тихо на «Оплату подбора», договор и даты на месте. */
    public function test_closed_with_debt_returns(): void
    {
        $deal = $this->deal(Preset::Alfa, 'Подписание');
        $deal->forceFill(['contract_signed_at' => now()])->save();
        $offer = $deal->offer->fresh();
        $deal->finish(now());
        $offer->forceFill(['state' => OfferState::Delivered])->save();
        $offer->positions()->update(['stage_id' => $this->stage($offer->stage()->workflow_id, 'Сделка закрыта')->id]);
        Notification::fake();

        $deal = app(ReturnForFee::class)($deal->fresh(), $this->admin);

        $this->stands($deal, 'Оплата подбора');
        $this->assertNotNull($deal->contract_signed_at);
        Notification::assertNothingSent();
        $this->pay($deal, ChargeKind::Selection);
        $this->stands($deal, 'Сделка закрыта');
    }
}
