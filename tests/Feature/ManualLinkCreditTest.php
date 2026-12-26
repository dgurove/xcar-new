<?php

namespace Tests\Feature;

use App\Billing\Acquiring\LinkExists;
use App\Billing\Actions\AttachServiceCar;
use App\Billing\Actions\ClaimPayment;
use App\Billing\Actions\IssueServiceInvoice;
use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\VoidPayment;
use App\Billing\ChargeKind;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\PaymentState;
use App\Billing\PaymentSource;
use App\Billing\ServiceTitle;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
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
 * Разовая ссылка с машиной сделки засчитывается в сделку (09.10.2026, владелец; на проде Тужиков оплатил 53 000 ручной
 * ссылкой, а сделка назавтра выставила ему ещё 58 000). ДКП Т-Страхования: менеджер должен нам 80 000 по ссылке. Ошибка
 * здесь — деньги дважды: подбор на всю сумму после оплаты по ручной ссылке или две открытые ссылки на одну сделку.
 */
class ManualLinkCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Offer $offer;

    private function accepted(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.yookassa.shop_id' => '1', 'xcar.yookassa.secret' => 'test']);
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Тужиков Евгений', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Т-Страхование тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::TBank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 779000, 'owner_price' => 750000, 'asking_price' => 850000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $this->offer = $offer->fresh();

        return app(AcceptBid::class)(app(PlaceBid::class)($this->offer, $this->manager, 850000), $this->admin, 20000, scheme: DealScheme::OwnerDkp)->fresh();
    }

    private function walkTo(Deal $deal, string $name): void
    {
        $this->supplierTold($this->offer);
        for ($i = 0; $i < 14 && ($o = $this->offer->fresh())->stage()->name !== $name; $i++) {
            $stage = $o->stage();
            $exit = $stage->exitsFor(Actor::Manager, $deal)->first(fn ($e) => $e->label !== 'Отказываюсь');
            $exit
                ? app(TakeExit::class)($o, $exit, Actor::Manager, $this->manager)
                : app(TakeExit::class)($o, $stage->exitsFor(Actor::Staff, $deal)->first(fn ($e) => ! str_contains(mb_strtolower($e->label), 'отказ') && ! str_contains(mb_strtolower($e->label), 'не поступила')), Actor::Staff, $this->admin);
        }
        $this->assertSame($name, $this->offer->fresh()->stage()->name);
        $this->sendToManager($deal);
    }

    private function manual(float $amount, ?Offer $offer = null, string $name = 'Тужиков Евгений Сергеевич'): Invoice
    {
        return app(IssueServiceInvoice::class)(['name' => $name], $this->admin, $amount, ServiceTitle::DEFAULT, $offer);
    }

    private function selection(Deal $deal): ?Invoice
    {
        return $deal->fresh()->issuedInvoices()->where('kind', ChargeKind::Selection)->first();
    }

    /** Зачёт по счёту подбора: сумма счёта та же, оплачено зачётом, ссылка сделки на остаток. */
    private function assertSelection(Deal $deal, float $total, float $credited, ?float $link = null): Invoice
    {
        $selection = $this->selection($deal);
        $this->assertEqualsWithDelta($total, $selection->total, 0.01);
        $this->assertEqualsWithDelta($credited, (float) $selection->payments()->where('source', PaymentSource::Credit)->sum('amount'), 0.01);
        if ($link !== null) {
            $this->assertEqualsWithDelta($link, $selection->openLink()->amount, 0.01);
        }

        return $selection;
    }

    public function test_paid_manual_link_is_credited_to_selection(): void
    {
        $deal = $this->accepted();
        $manual = $this->manual(50000, $this->offer);
        $this->assertSame($deal->id, $manual->credit_deal_id);
        $this->assertNull($manual->deal_id);
        $this->assertTrue($manual->isService());
        app(RecordPayment::class)($manual->fresh(), $this->admin, 50000, now(), PaymentSource::Bank);

        $this->walkTo($deal, 'Связаться с владельцем');

        $this->assertSelection($deal, 80000, 50000, link: 30000);
        $this->assertEqualsWithDelta(0, $deal->fresh()->creditExtra(), 0.01);
    }

    public function test_full_credit_pays_selection_and_pay_step_passes(): void
    {
        $deal = $this->accepted();
        app(RecordPayment::class)($this->manual(80000, $this->offer)->fresh(), $this->admin, 80000, now(), PaymentSource::Bank);

        $this->walkTo($deal, 'Подписанный договор');
        $this->assertSame(InvoiceState::Paid, $this->assertSelection($deal, 80000, 80000)->state);

        $stage = $this->offer->fresh()->stage();
        app(TakeExit::class)($this->offer->fresh(), $stage->exitsFor(Actor::Manager, $deal)->firstWhere('label', 'Договор приложен'), Actor::Manager, $this->manager);
        $this->assertSame('Сделка закрыта', $this->offer->fresh()->stage()->name);
    }

    /** 23.11.2026, 2611123940: менеджер заявил оплату, деньги пришли зачётом — заявка занимала остаток, и зачёт не ложился никуда. */
    public function test_credit_confirms_manager_claim(): void
    {
        $deal = $this->accepted();
        $this->walkTo($deal, 'Связаться с владельцем');
        $selection = $this->selection($deal);
        $claim = app(ClaimPayment::class)($selection->fresh(), $this->manager, 80000, now());
        $this->assertSame(PaymentState::Claimed, $claim->fresh()->state);

        $manual = app(IssueServiceInvoice::class)(['name' => 'Другой плательщик'], $this->admin, 80000, ServiceTitle::DEFAULT, $this->offer, force: true);
        app(RecordPayment::class)($manual->fresh(), $this->admin, 80000, now(), PaymentSource::Bank);

        $claim->refresh();
        $this->assertSame(PaymentState::Confirmed, $claim->state);
        $this->assertSame(PaymentSource::Credit, $claim->source);
        $this->assertSame($manual->id, $claim->credit_invoice_id);
        $this->assertSame(InvoiceState::Paid, $selection->fresh()->state);
        $this->assertSame(1, $selection->fresh()->allPayments()->count());
        $this->assertEqualsWithDelta(0, $deal->fresh()->creditExtra(), 0.01);
    }

    public function test_refund_releases_credit(): void
    {
        $deal = $this->accepted();
        $manual = $this->manual(50000, $this->offer);
        $payment = app(RecordPayment::class)($manual->fresh(), $this->admin, 50000, now(), PaymentSource::Bank);
        $this->walkTo($deal, 'Связаться с владельцем');
        $this->assertSelection($deal, 80000, 50000);

        app(VoidPayment::class)($payment, $this->admin, 'возврат');

        $this->assertSelection($deal, 80000, 0, link: 80000);
    }

    public function test_open_manual_link_lives_next_to_deal_link(): void
    {
        $deal = $this->accepted();
        $manual = $this->manual(80000, $this->offer);

        $this->walkTo($deal, 'Связаться с владельцем');

        $this->assertNotNull($manual->fresh()->openLink());
        $this->assertNotNull($this->selection($deal)->openLink());
        // Оплатили обе — подбор закрыт зачётом своей ссылки, ручная сверх сделки.
        app(RecordPayment::class)($this->selection($deal), $this->admin, 80000, now(), PaymentSource::Bank);
        app(RecordPayment::class)($manual->fresh(), $this->admin, 80000, now(), PaymentSource::Bank);
        $this->assertEqualsWithDelta(80000, $deal->fresh()->creditExtra(), 0.01);
    }

    public function test_manual_link_taken_before_deal_is_adopted(): void
    {
        $deal = $this->accepted();
        // Ссылка по этой машине, взятая до сделки: машина записана, сделки у неё не было.
        $manual = $this->manual(50000);
        $manual->update(['offer_id' => $this->offer->id, 'credit_deal_id' => null]);
        app(RecordPayment::class)($manual->fresh(), $this->admin, 50000, now(), PaymentSource::Bank);

        $this->walkTo($deal, 'Связаться с владельцем');

        $this->assertSame($deal->id, $manual->fresh()->credit_deal_id);
        $this->assertSelection($deal, 80000, 50000);
    }

    public function test_existing_link_warns_but_force_creates_second(): void
    {
        $deal = $this->accepted();
        $this->walkTo($deal, 'Связаться с владельцем');
        $own = $this->selection($deal)->openLink();

        try {
            $this->manual(10000, $this->offer, 'Кто-то другой');
            $this->fail('вторая ссылка по сделке без «Всё равно создать»');
        } catch (LinkExists $e) {
            $this->assertSame($own->id, $e->link->id);
        }
        $extra = app(IssueServiceInvoice::class)(['name' => 'Кто-то другой'], $this->admin, 10000, ServiceTitle::DEFAULT, $this->offer, force: true);
        $this->assertNotNull($extra->openLink());
        $this->assertNotNull($own->fresh()->isOpen() ? $own : null);

        // Из CRM плательщика не спрашивают (22.11.2026): сторона — служебная «Плательщик по ссылке», «ссылка уже есть» — только по
        // машине; после — туда же, откуда создавали, с окном ссылки.
        $this->actingAs($this->admin)->post('http://'.config('xcar.crm_host').'/work/money/service', ['amount' => '20 000', 'title' => ServiceTitle::DEFAULT])
            ->assertRedirect('/work/money?tab=fees&peek='.($new = Invoice::where('kind', ChargeKind::Service)->latest('id')->first())->id);
        $this->assertTrue($new->party->isLinkPayer());
        $this->assertNull($new->manager_id);
    }

    public function test_attaching_later_credits_partly_paid_selection_and_rest_is_extra(): void
    {
        $deal = $this->accepted();
        $manual = $this->manual(53000);
        app(RecordPayment::class)($manual->fresh(), $this->admin, 53000, now(), PaymentSource::Bank);
        $this->walkTo($deal, 'Связаться с владельцем');
        app(RecordPayment::class)($this->selection($deal), $this->admin, 30000, now(), PaymentSource::Bank);

        app(AttachServiceCar::class)($manual->fresh(), $this->offer, null, $this->admin);

        $this->assertSame($deal->id, $manual->fresh()->credit_deal_id);
        $this->assertSame(InvoiceState::Paid, $this->assertSelection($deal, 80000, 50000)->state);
        $this->assertEqualsWithDelta(3000, $deal->fresh()->creditExtra(), 0.01);
        $this->assertSame(1, $deal->fresh()->issuedInvoices()->where('kind', ChargeKind::Selection)->count());
    }

    public function test_unbinding_releases_credit(): void
    {
        $deal = $this->accepted();
        $manual = $this->manual(50000, $this->offer);
        app(RecordPayment::class)($manual->fresh(), $this->admin, 50000, now(), PaymentSource::Bank);
        $this->walkTo($deal, 'Связаться с владельцем');
        $this->assertSelection($deal, 80000, 50000);

        app(AttachServiceCar::class)($manual->fresh(), null, null, $this->admin);

        $this->assertNull($manual->fresh()->credit_deal_id);
        $this->assertSelection($deal, 80000, 0);
    }

    public function test_share_text_names_payer_car_and_amount(): void
    {
        $deal = $this->accepted();
        $this->walkTo($deal, 'Связаться с владельцем');
        $link = $this->selection($deal)->openLink();

        // Без имени плательщика (18.11.2026): ссылку оплачивает кто угодно.
        $lines = explode("\n", $link->message());
        $this->assertStringStartsWith('ТС', $lines[0]);
        $this->assertSame("80\u{00A0}000\u{00A0}₽", $lines[1]);
        $this->assertSame('Ссылка на оплату по СБП или банковской картой:', $lines[2]);
    }

    /**
     * «Нам должны» — счёт сделки со ссылкой и ручная оплата по ссылке одним списком (17.11.2026: вкладки ссылок больше нет),
     * ТС у строки, что со ссылкой — словом, «Откуда» — чипом; карточка разовой — её ссылка; аннулированный из списка уходит.
     */
    public function test_owed_list_shows_deal_and_manual_links(): void
    {
        $deal = $this->accepted();
        $this->walkTo($deal, 'Связаться с владельцем');
        $manual = $this->manual(10000, null, 'Морковин  Дмитрий Евгеньевич');
        $manual->update(['car_title' => 'Lada Vesta']);
        $crm = 'http://'.config('xcar.crm_host');
        $this->actingAs($this->admin);

        // «Оплаты» по менеджерам (18.11.2026): строки людей; ручная оплата без менеджера — «Без менеджера», внутри — машиной.
        $this->get($crm.'/work/money')->assertOk()->assertSee('Тужиков')->assertSee('Без менеджера')->assertDontSee('Взятые в работу')->assertDontSee('facet-on', false);
        $this->get($crm.'/work/money/managers/'.$deal->buyer_id.'?tab=fees')->assertOk()->assertSee('ссылку не открывали');
        $this->get($crm.'/work/money/managers/none?tab=fees')->assertOk()->assertSee('Lada Vesta');
        $this->get($crm.'/work/money?q='.urlencode('морковин дмитрий'))->assertOk()->assertSee('data-detail-key="'.$manual->id.'"', false)->assertDontSee('data-detail-key="'.$this->selection($deal)->id.'"', false);
        // Старый адрес вкладки ссылок — список «Нам должны».
        $this->get($crm.'/work/money?tab=links')->assertOk()->assertSee('Без менеджера');

        $link = $manual->openLink();
        $this->get($crm.'/work/money?peek='.$manual->id, ['Turbo-Frame' => 'detail'])->assertOk()->assertSee('link-'.$link->id.'-car:open', false);
        $this->get($crm.'/work/money?tab=links&peek='.$link->id, ['Turbo-Frame' => 'detail'])->assertOk()->assertSee('link-'.$link->id.'-car:open', false);
        $this->delete($crm.'/work/money/links/'.$link->id)->assertRedirect();
        $this->assertSame(InvoiceState::Void, $manual->fresh()->state);
        // Строки «Без менеджера» больше нет («Без менеджера» есть ещё в поле «Менеджер» у «Создать ссылку»).
        $this->get($crm.'/work/money')->assertDontSee('/work/money/managers/none', false);
    }
}
