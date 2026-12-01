<?php

namespace Tests\Feature;

use App\Billing\ChargeKind;
use App\Billing\InvoiceState;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\AnswerCounter;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\ReviseBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\ShowToManager;
use App\Offers\BidKind;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Debts\Actions\FreezeAccess;
use App\Offers\Debts\Actions\SettleFreezes;
use App\Offers\Debts\Debt;
use App\Offers\Debts\DebtFreeze;
use App\Offers\Debts\Freezes;
use App\Offers\Debts\ManagerDebts;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Заморозка доступа менеджера за долги по сделкам (01.12.2026, владелец: «очень важно закрыть все дыры, чтобы они нигде не могли
 * подтверждать предложения, пока у них активна заморозка»; «снять может либо менеджер, совершив действие, либо админ, но только
 * тот, кто её повесил»). Деньги и доступ: ошибка молчаливая — замороженный подтверждает, или заморозка не снимается после дела.
 */
class DebtFreezeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $other;

    private User $manager;

    private Vendor $vendor;

    public function test_freeze_closes_every_confirmation_door_until_the_awaited_step_is_done(): void
    {
        $deal = $this->dealWaitingSigned();
        $spare = $this->openOffer();
        $bid = app(PlaceBid::class)($spare, $this->manager, 1050000);

        $debt = ManagerDebts::find($deal, Debt::STEP);
        $this->assertNotNull($debt, 'ждём подписанный договор — долг');
        $req = Requirement::where('deal_id', $deal->id)->whereNull('done_at')->sole();
        $this->assertSame('req:'.$req->stage_id.'@'.$deal->offer->position()->entered_at->getTimestamp().':ask', $debt->anchor);

        // Модератору и менеджеру — нельзя; админ — можно.
        $this->actingAs($this->manager)->post(Surface::Crm->url('/settings/users/'.$this->manager->id.'/freeze'), ['picks' => [$deal->id.':'.Debt::STEP]])->assertForbidden();
        $this->actingAs($this->manager)->get(Surface::Crm->url('/settings/users/'.$this->manager->id.'/freeze'))->assertForbidden();
        // Шторка страницы менеджера — по открытию: его долги галками.
        $this->actingAs($this->admin)->get(Surface::Crm->url('/settings/users/'.$this->manager->id.'/freeze'))->assertOk()->assertSee($deal->offer->titleWithYear());
        app(FreezeAccess::class)($deal, Debt::STEP, $this->admin);
        $this->assertTrue(Freezes::on($this->manager->fresh()));
        // Второй раз ту же сделку не заморозить.
        $this->assertThrows(fn () => app(FreezeAccess::class)($deal->fresh(), Debt::STEP, $this->other), ValidationException::class);

        // Сайт: подтверждение — назад с окном, подтверждения нет.
        $other = $this->openOffer();
        $this->actingAs($this->manager)->from(Surface::Site->url('/offers/'.$other->number))
            ->post(Surface::Site->url('/offers/'.$other->number.'/confirm'), ['amount' => '1 050 000'])
            ->assertRedirect()->assertSessionHas('ice');
        $this->assertFalse($other->bids()->exists());
        // Действия сами (Telegram ходит мимо HTTP): подтвердить, изменить своё, «Согласен» на контрпредложение.
        $this->assertThrows(fn () => app(PlaceBid::class)($other->fresh(), $this->manager->fresh(), 1050000), ValidationException::class, Freezes::MESSAGE);
        $this->assertThrows(fn () => app(ReviseBid::class)($bid->fresh(), BidKind::Buyer, 1060000, $this->manager->fresh()), ValidationException::class, Freezes::MESSAGE);
        $bid->forceFill(['counter_amount' => 1070000, 'counter_state' => 'pending'])->save();
        $this->assertThrows(fn () => app(AnswerCounter::class)($bid->fresh(), $this->manager->fresh(), true), ValidationException::class, Freezes::MESSAGE);
        // Отказаться от контрпредложения можно: это не подтверждение (как в Telegram).
        $this->actingAs($this->manager)->from(Surface::Site->url('/offers/'.$spare->number))
            ->post(Surface::Site->url('/confirmations/'.$bid->id.'/counter/answer'), ['agree' => 0])->assertRedirect()->assertSessionMissing('ice');
        $this->assertNotSame('pending', $bid->fresh()->counter_state);

        // Окно у менеджера на сайте; лёд на кнопках «Предложений».
        $this->actingAs($this->manager)->get(Surface::Site->url('/deals'))->assertOk()->assertSee('Ваш аккаунт заморожен')->assertSee('Из-за них заморожен аккаунт');
        $this->actingAs($this->manager)->get(Surface::Site->url('/offers'))->assertOk()->assertSee('ice-zone', false);

        // Снять может только поставивший.
        $freeze = DebtFreeze::open()->sole();
        $this->actingAs($this->other)->post(Surface::Crm->url('/work/freezes/'.$freeze->id.'/lift'))->assertForbidden();
        $this->assertTrue($freeze->fresh()->isOpen());

        // Срок просьбы вышел (сделка ушла в «Спросить менеджера») — просьба та же, заморозка держится.
        $req->update(['due_at' => now()->subDay()]);
        app(SettleFreezes::class)->sweep();
        $this->assertTrue($freeze->fresh()->isOpen());
        // Просьбу завели заново (договор отозвали и отправили снова) — ждём того же, заморозка держится.
        $req->update(['done_at' => now()]);
        $again = $req->replicate();
        $again->forceFill(['done_at' => null, 'created_at' => now()])->save();
        app(SettleFreezes::class)->sweep();
        $this->assertTrue($freeze->fresh()->isOpen());

        // Шаг пройден — заморозка снята сама, менеджер снова подтверждает.
        $offer = $deal->offer->fresh();
        $exit = $offer->stage()->exitsFor(\App\Workflow\Actor::Staff, $deal->fresh())->first(fn ($e) => ! str_contains(mb_strtolower($e->label), 'отказ'));
        app(\App\Workflow\Actions\TakeExit::class)($offer, $exit, \App\Workflow\Actor::Staff, $this->admin);
        $freeze->refresh();
        $this->assertFalse($freeze->isOpen());
        $this->assertSame(DebtFreeze::DONE, $freeze->lift_reason);
        Freezes::forget();
        $this->assertFalse(Freezes::on($this->manager->fresh()));
        app(PlaceBid::class)($other->fresh(), $this->manager->fresh(), 1050000);
        $this->assertTrue($other->bids()->exists());
    }

    public function test_author_lifts_and_two_deals_need_both(): void
    {
        $one = $this->dealWaitingSigned();
        $two = $this->dealWaitingSigned();
        $this->actingAs($this->admin)->post(Surface::Crm->url('/settings/users/'.$this->manager->id.'/freeze'), ['picks' => [$one->id.':step', $two->id.':step']])
            ->assertRedirect()->assertSessionHas('toast');
        $this->assertSame(2, DebtFreeze::open()->count());

        // Первая сделка закрылась — одна заморозка ещё держит.
        $one->update(['closed_at' => now()]);
        app(SettleFreezes::class)->sweep();
        $this->assertSame(DebtFreeze::CLOSED, DebtFreeze::where('deal_id', $one->id)->sole()->lift_reason);
        Freezes::forget();
        $this->assertTrue(Freezes::on($this->manager->fresh()));

        // Вторую снимает автор.
        $freeze = DebtFreeze::open()->sole();
        $this->actingAs($this->admin)->post(Surface::Crm->url('/work/freezes/'.$freeze->id.'/lift'))->assertRedirect();
        $this->assertSame(DebtFreeze::ADMIN, $freeze->fresh()->lift_reason);
        Freezes::forget();
        $this->assertFalse(Freezes::on($this->manager->fresh()));
    }

    public function test_fee_freeze_lifts_only_when_money_comes(): void
    {
        $deal = $this->dealWaitingSigned();
        $fee = $deal->issuedInvoices()->where('kind', ChargeKind::Selection)->first();
        if (! $fee) {
            $fee = $deal->issuedInvoices()->create(['kind' => ChargeKind::Selection, 'seller' => 'prime', 'total' => 30000, 'paid' => 0, 'state' => InvoiceState::Issued,
                'issued_at' => now(), 'year' => now()->year, 'number' => 9001, 'offer_id' => $deal->offer_id,
                'party_id' => \App\Billing\Party::firstOrCreate(['inn' => '4401116480'], ['kind' => 'company', 'name' => 'ПАО «Совкомбанк»'])->id]);
        }
        $fee->forceFill(['shown_at' => now(), 'state' => InvoiceState::Issued, 'paid' => 0])->save();
        $debt = ManagerDebts::find($deal->fresh(), Debt::FEE);
        $this->assertNotNull($debt, 'счёт подбора показан и не оплачен — долг');
        app(FreezeAccess::class)($deal->fresh(), Debt::FEE, $this->admin);

        // Шаг сдвинулся, а денег нет — заморозка держится.
        app(SettleFreezes::class)->sweep();
        $this->assertSame(1, DebtFreeze::open()->count());

        // «Оплатил наличными» — ещё не деньги: заморозка держится, а нового долга по такому счёту нет.
        $claim = \App\Billing\Payment::create(['invoice_id' => $fee->id, 'party_id' => $fee->party_id, 'amount' => $fee->total, 'paid_at' => now(), 'source' => \App\Billing\PaymentSource::Cash, 'state' => \App\Billing\PaymentState::Claimed, 'created_by' => $this->manager->id]);
        app(SettleFreezes::class)->sweep();
        $this->assertSame(1, DebtFreeze::open()->count());
        $this->assertNull(ManagerDebts::find($deal->fresh(), Debt::FEE), 'заявленная оплата — наша проверка, не долг');
        $claim->delete();

        // Счёт перевыставили (аннулирован, выставлен новый) — заморозка переезжает на новый, а не снимается.
        $fee->forceFill(['state' => InvoiceState::Void, 'voided_at' => now()])->save();
        $next = $fee->replicate();
        $next->forceFill(['number' => $fee->number + 1, 'state' => InvoiceState::Issued, 'voided_at' => null, 'total' => 25000])->save();
        app(SettleFreezes::class)->sweep();
        $freeze = DebtFreeze::open()->sole();
        $this->assertSame('inv:'.$next->id, $freeze->anchor);
        $this->assertStringContainsString('25', $freeze->task);

        $next->forceFill(['paid' => $next->total, 'state' => InvoiceState::Paid])->save();
        app(SettleFreezes::class)->sweep();
        $this->assertSame(0, DebtFreeze::open()->count());
    }

    private function dealWaitingSigned(): Deal
    {
        $offer = $this->openOffer(route: true);
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer, $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-'.random_int(10, 99)], 'buyer' => ['kind' => 'person',
            'name' => 'Корабельников Роман', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $this->manager);
        $this->passportFor($deal->fresh()->contract->buyer);
        $owner = \App\Billing\Party::firstOrCreate(['inn' => '4401116480'], ['kind' => 'company', 'name' => 'ПАО «Совкомбанк»']);
        DealContract::for($deal->fresh())->update(['seller_party_id' => $owner->id]);
        app(ShowToManager::class)->contract($deal->fresh(), $this->admin);
        app(EnterStage::class)($offer->fresh(), $this->stage('Подписанный договор'));
        $this->assertTrue(Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists());

        return $deal->fresh();
    }

    private function openOffer(bool $route = false): Offer
    {
        $offer = Offer::create(['vendor_id' => $this->vendor->id, 'supplier_vat' => 5, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->car->update(['vin' => 'LZZ7CCWD8PC5'.random_int(10000, 99999), 'year' => 2023, 'pts' => '1643021096621'.random_int(10, 99), 'color' => 'Белый']);
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        // Шаг приёма нужен только сделке; запасной машине хватит открытого приёма.
        $route && app(EnterStage::class)($offer, $this->stage('Приём подтверждений'));

        return $offer->fresh();
    }

    private function stage(string $name): ?Stage
    {
        return Stage::where('workflow_id', $this->vendor->workflow(Track::Sale)->id)->where('name', $name)->first();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Notification::fake();
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Андрей Кузнецов', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->other = User::create(['name' => 'Екатерина Кузнецова', 'phone' => '79000000003', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($this->vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
    }
}
