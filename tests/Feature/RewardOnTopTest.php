<?php

namespace Tests\Feature;

use App\Billing\Actions\RecordPayment;
use App\Billing\ChargeKind;
use App\Billing\InvoiceState;
use App\Billing\PaymentSource;
use App\Http\Middleware\TouchSeen;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\ApplyReprice;
use App\Offers\Actions\CheckBuyer;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\ShowToManager;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Тумблер «Вознаграждение в сумме» (04.12.2026, владелец по 235: «815 это ТС + подбор, 85 это вознаграждение»): `deals.amount` —
 * всего, что платит покупатель; сумма сделки (`Deal::salePrice`) стоит, когда тумблер переключают; вознаграждение сверху её
 * двигает всего, а счёт за ТС от него не меняется. Ошибка здесь молчалива и дорогая: не тот счёт покупателю.
 */
class RewardOnTopTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private function deal(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Тужиков Евгений', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        $exit = $offer->fresh()->position(Track::Sale)->stage->exits->firstWhere('label', 'Автомобиль забрал');
        app(TakeExit::class)($offer->fresh(), $exit, Actor::Manager, $this->manager);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Покупаев Пётр Петрович', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $this->manager);
        $this->passportFor($deal->fresh()->contract->buyer);

        return $deal->fresh();
    }

    /**
     * Сначала вознаграждение, потом счёт (07.12.2026, владелец по 819056: «Алина отправила счёт, не подумав, включено ли вознаграждение»):
     * пока не назначено — дело «Назначить вознаграждение», счёт и договор не уходят; вписанный 0 — решение, счёт уходит.
     */
    public function test_reward_first_then_invoice(): void
    {
        $deal = $this->deal();
        $this->money($deal, ['commission' => '', 'reward_in_sum' => '0']);
        $deal->refresh();
        $this->assertTrue($deal->rewardBlocks());
        $this->assertSame('commission', $deal->invoiceGap());
        $invoice = $this->invoice($deal);
        CheckBuyer::mark($deal, $this->admin);
        $this->withoutMiddleware(TouchSeen::class)->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/invoices/'.$invoice->id.'/show')
            ->assertSessionHasErrors(['show' => ShowToManager::REWARD_FIRST])
            // Ключа `show` в форме нет — отказ ещё и красным тостом (`ToastLostErrors`, 11.12.2026: Алина видела только «Сохраняем…»).
            ->assertSessionHas('toast-danger', ShowToManager::REWARD_FIRST);
        $this->assertNull($invoice->fresh()->shown_at);
        // В «Продаже» вместо «Отправить менеджеру» — «Назначить вознаграждение» (`x-deal.reward-first`).
        $html = \Illuminate\Support\Facades\Blade::render('<x-deal.money :deal="$deal"/>', ['deal' => $deal->fresh()]);
        $this->assertStringContainsString('Назначить вознаграждение', $html);
        $this->assertStringNotContainsString('/invoices/'.$invoice->id.'/show', $html);

        $this->money($deal, ['commission' => '0', 'reward_in_sum' => '0']);
        $this->assertSame('send', $deal->fresh()->invoiceGap());
        $this->withoutMiddleware(TouchSeen::class)->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/invoices/'.$invoice->id.'/show')->assertSessionHasNoErrors();
        $this->assertNotNull($invoice->fresh()->shown_at);
    }

    private function invoice(Deal $deal)
    {
        return $deal->fresh()->issuedInvoices()->where('kind', ChargeKind::Sale)->where('state', '!=', InvoiceState::Void)->sole();
    }

    private function money(Deal $deal, array $data): void
    {
        $this->actingAs($this->admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', $data)->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * Окно денег одним сохранением (20.12.2026, владелец по Howo 2612125427: «пока менял цену сделки, НДС и т. д., постоянно
     * страница обновлялась»): НДС и вознаграждение — одним PUT, счёт за ТС один и с новой ставкой, ответ окну — потоком; окно,
     * открытое до чужой правки, не перезаписывает её; «Сохранить» без правки не пишет вознаграждение в «Историю» снова.
     */
    public function test_one_save_with_vat_and_stale_guard(): void
    {
        $deal = $this->deal();
        $sig = $deal->moneySig();
        $sale = json_encode(['c' => false, 'w' => false, 's' => []]);
        $this->actingAs($this->admin)->withHeaders(['Accept' => 'text/vnd.turbo-stream.html, text/html'])
            ->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', ['commission' => '50 000', 'reward_in_sum' => '1', 'vat_rate' => '22', 'money_sig' => $sig, '_sale' => $sale])
            ->assertOk()->assertHeader('Content-Type', 'text/vnd.turbo-stream.html; charset=utf-8')
            ->assertSee('action="sheet-done"', false)->assertSee('data-sale="'.$deal->id.'"', false);
        $deal->refresh();
        $this->assertSame(50000, $deal->commission);
        $this->assertSame(22, $deal->contract->vat_rate);
        $this->assertSame(22, (int) $this->invoice($deal)->vat_rate, 'счёт один и с новой ставкой');

        // Окно, открытое до этой правки, — ошибка, деньги те же.
        $this->actingAs($this->admin)->from('http://crm.xcar.localhost/offers/'.$deal->offer->number)
            ->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', ['commission' => '10 000', 'reward_in_sum' => '1', 'money_sig' => $sig])
            ->assertRedirect()->assertSessionHasErrors('stale');
        $this->assertSame(50000, $deal->fresh()->commission);

        // Без правки — ни строки вознаграждения в «Истории», ни нового счёта.
        $invoice = $this->invoice($deal)->id;
        $notes = $deal->offer->events()->count();
        $this->money($deal, ['commission' => '50 000', 'reward_in_sum' => '1', 'vat_rate' => '22', 'money_sig' => $deal->fresh()->moneySig()]);
        $this->assertSame($notes, $deal->offer->events()->count());
        $this->assertSame($invoice, $this->invoice($deal)->id);
    }

    public function test_toggle_keeps_sum_and_moves_total(): void
    {
        $deal = $this->deal();
        $this->assertFalse($deal->rewardOnTop(), 'обычная сделка — в сумме');
        $this->assertSame(1050000, $deal->salePrice());
        $this->assertEqualsWithDelta(1020000, $this->invoice($deal)->total, 0.01);

        // Сверху: сумма та же, всего = сумма + вознаграждение, счёт — вся сумма.
        $this->money($deal, ['commission' => '30 000', 'reward_in_sum' => '0']);
        $deal->refresh();
        $this->assertTrue($deal->rewardOnTop());
        $this->assertSame(1050000, $deal->salePrice());
        $this->assertSame(1080000, $deal->amount);
        $this->assertEqualsWithDelta(1050000, $this->invoice($deal)->total, 0.01);

        // Другое вознаграждение сверху — сумма стоит, всего за ним.
        $this->money($deal, ['commission' => '50 000', 'reward_in_sum' => '0']);
        $deal->refresh();
        $this->assertSame(1100000, $deal->amount);
        $this->assertSame(1050000, $deal->salePrice());
        $this->assertEqualsWithDelta(1050000, $this->invoice($deal)->total, 0.01);

        // Сверху пустое — не назначено (07.12.2026, владелец по 819056: молчаливый 0 пропускал счёт без решения), 0 — только вписанный.
        $this->money($deal, ['commission' => '', 'reward_in_sum' => '0']);
        $deal->refresh();
        $this->assertNull($deal->commission);
        $this->assertSame(1050000, $deal->amount);
        $this->assertTrue($deal->rewardPending());
        $this->money($deal, ['commission' => '0', 'reward_in_sum' => '0']);
        $deal->refresh();
        $this->assertSame(0, $deal->commission);
        $this->assertFalse($deal->rewardPending());

        // Обратно в сумме — сумма та же, вознаграждение внутри неё.
        $this->money($deal, ['commission' => '30 000', 'reward_in_sum' => '1']);
        $deal->refresh();
        $this->assertFalse($deal->rewardOnTop());
        $this->assertSame(1050000, $deal->amount);
        $this->assertEqualsWithDelta(1020000, $this->invoice($deal)->total, 0.01);
    }

    /** Платили банком — деньги закрыты, но вознаграждение сверху от той же суммы ставится, счёт тот же (`Deal::paidRewardBase`). */
    public function test_paid_by_bank_takes_reward_on_top_only(): void
    {
        $deal = $this->deal();
        $invoice = $this->invoice($deal);
        app(RecordPayment::class)($invoice->fresh(), $this->admin, 100000, now(), PaymentSource::Bank);
        $deal = $deal->fresh();
        $this->assertFalse($deal->moneyEditable());
        $this->assertSame('paid', $deal->moneyLock()[0]);
        $this->assertSame(1020000, $deal->paidRewardBase(), 'сумма, от которой считается счёт: 1 050 000 − 30 000 в сумме');

        // Другая сумма — нельзя: счёт поменялся бы.
        $this->actingAs($this->admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', ['sum' => '1 050 000', 'commission' => '40 000', 'reward_in_sum' => '0', 'loss' => '1'])
            ->assertSessionHasErrors('commission');

        // Шторка «Деньги сделки»: сумма — та же база, сверху 40 000.
        $this->money($deal, ['sum' => '1 020 000', 'commission' => '40 000', 'reward_in_sum' => '0', 'loss' => '1']);
        $deal->refresh();
        $this->assertTrue($deal->rewardOnTop());
        $this->assertSame(40000, $deal->commission);
        $this->assertSame(1060000, $deal->amount);
        $this->assertSame($invoice->id, $this->invoice($deal)->id, 'оплаченный счёт не перевыставлен');
        $this->assertEqualsWithDelta(1020000, $this->invoice($deal)->total, 0.01);
    }

    /**
     * Подбор ссылкой оплачен, счёт за ТС нет (16.12.2026, 835137/2026, `Deal::paidLinkOnly`): счёт за ТС правится в шторке «Деньги
     * сделки», вознаграждение — что осталось; оплаченный подбор тот же. Ручного счёта за ТС («Ещё счёт») нет, а счёт за ТС по
     * договору комиссии без НДС поставщика — без НДС, и у ручной двери (`IssueDealInvoice`).
     */
    public function test_paid_link_moves_car_invoice_and_reward(): void
    {
        $deal = $this->deal();
        $this->money($deal, ['commission' => '30 000', 'reward_in_sum' => '1', 'car_price' => '1 000 000']);
        $deal = $deal->fresh();
        $link = $deal->issuedInvoices()->where('kind', ChargeKind::Selection)->where('state', '!=', InvoiceState::Void)->sole();
        $this->assertEqualsWithDelta(20000, $link->total, 0.01);
        app(RecordPayment::class)($link->fresh(), $this->admin, 20000, now(), PaymentSource::Bank);
        $deal = $deal->fresh();
        $this->assertFalse($deal->moneyEditable());
        $this->assertSame(20000, $deal->paidLinkOnly());

        // Ниже закупочной — нельзя.
        $this->actingAs($this->admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', ['keep_paid' => '1', 'car_price' => '900 000'])
            ->assertSessionHasErrors('car_price');
        $this->money($deal, ['keep_paid' => '1', 'car_price' => '980 000']);
        $deal->refresh();
        $this->assertSame(50000, $deal->commission, '1 050 000 − 980 000 − оплаченные 20 000');
        $this->assertSame(1050000, $deal->amount, 'сумма сделки та же');
        $car = $this->invoice($deal);
        $this->assertEqualsWithDelta(980000, $car->total, 0.01);
        $this->assertNull($car->vat_rate, 'комиссия без НДС поставщика — без НДС');
        $this->assertSame($link->id, $deal->issuedInvoices()->where('kind', ChargeKind::Selection)->where('state', '!=', InvoiceState::Void)->sole()->id, 'оплаченный подбор не перевыставлен');

        // «Ещё счёт» за ТС не выставляет.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/invoices?offer='.$deal->offer->number,
            ['party_id' => $car->party_id, 'kind' => 'sale', 'amount' => '4060000', 'due_at' => now()->toDateString()])->assertSessionHasErrors('kind');
        // Ручная дверь счёта за ТС (аукцион) — ставка договора, а не 5 % ПРАЙМ.
        $manual = app(\App\Billing\Actions\IssueDealInvoice::class)($deal, $this->admin, $car->party, ChargeKind::Sale, 980000, now()->addDays(3));
        $this->assertNull($manual->vat_rate);
    }

    public function test_reprice_keeps_reward_on_top(): void
    {
        $deal = $this->deal();
        $this->money($deal, ['commission' => '30 000', 'reward_in_sum' => '0']);
        // Новая цена подтверждения — новая сумма сделки, вознаграждение остаётся сверху.
        app(ApplyReprice::class)->updateDeal($deal->fresh(), 950000, $this->admin, 1100000);
        $deal->refresh();
        $this->assertSame(1100000, $deal->salePrice());
        $this->assertSame(1130000, $deal->amount);
        $this->assertSame(30000, $deal->commission);
    }
}
