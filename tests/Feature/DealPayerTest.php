<?php

namespace Tests\Feature;

use App\Billing\Acquiring\AcquiringPayment;
use App\Billing\Acquiring\Actions\CreatePayLink;
use App\Billing\Acquiring\Actions\EnsurePayLink;
use App\Billing\Acquiring\Actions\SettleAcquiring;
use App\Billing\Acquiring\Checkout;
use App\Billing\Acquiring\PayerKind;
use App\Billing\Acquiring\PayLink;
use App\Billing\Actions\IssueFeeContract;
use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\VoidPayment;
use App\Billing\Bank\Actions\MatchTransaction;
use App\Billing\Bank\Transaction;
use App\Billing\Documents\PaymentQr;
use App\Billing\InvoiceState;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PaymentSource;
use App\Billing\Seller;
use App\Chats\Message;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\SetDealPayer;
use App\Offers\Actions\SyncDealInvoices;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Плательщик сделки — один на счёт и ссылку (16.11.2026, владелец: «два способа оплаты одной суммы, а не два разных платежа»;
 * «у счёта тоже необязательно менеджер»). Ошибка молчаливая и дорогая: счёт не тому человеку, закупочная в счёте постороннему,
 * удержание вознаграждения из чужих денег, ссылка на одного, счёт на другого.
 */
class DealPayerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private function deal(DealScheme $scheme = DealScheme::Prime, string $format = 'commission'): Deal
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.yookassa.shop_id' => '1', 'xcar.yookassa.secret' => 'test']);
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Иван Орлов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => $format]);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        // НДС поставщика 5 % — как ставка ПРАЙМ: счёт за ТС одной строкой с подбором (20.11.2026, `Deal::splitsSelection`; раздельные — `SupplierVatTest`).
        $offer = Offer::create(['vendor_id' => $vendor->id, 'supplier_vat' => 5, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: $scheme,
            ownerPrice: $scheme === DealScheme::Insurer ? 750000 : null);
        $exit = $offer->fresh()->position(Track::Sale)->stage->exits->firstWhere('label', 'Автомобиль забрал');
        app(TakeExit::class)($offer->fresh(), $exit, Actor::Manager, $this->manager);
        $this->sendToManager($deal);

        return $deal->fresh();
    }

    /** ПРАЙМ, договор на менеджера, платит он — счёт одной строкой за вычетом вознаграждения. */
    private function managerDeal(): Deal
    {
        $deal = $this->deal();
        app(SaveDealContract::class)(DealContract::for($deal), ['buyer_id' => 'me'], $this->manager);
        $this->passportFor($this->manager);

        return $deal->fresh();
    }

    private function sale(Deal $deal)
    {
        return $deal->fresh()->issuedInvoices()->where('state', '!=', InvoiceState::Void)->sole();
    }

    public function test_other_organization_gets_one_line_invoice_and_link_and_back_to_manager(): void
    {
        $deal = $this->managerDeal();
        $before = $this->sale($deal);
        $this->assertSame($this->manager->fresh()->party_id, $before->party_id);
        $this->assertEqualsWithDelta(1020000, $before->remaining(), 0.01);

        $party = app(SetDealPayer::class)($deal, $this->manager, ['payer' => 'new', 'kind' => 'company', 'name' => 'ООО Ромашка', 'inn' => '7700000000', 'email' => 'buh@romashka.ru']);
        $invoice = $this->sale($deal);
        $this->assertSame($party->id, $invoice->party_id);
        $this->assertSame(InvoiceState::Void, $before->fresh()->state);
        // Одна строка за вычетом вознаграждения, кто бы ни платил (18.11.2026: вознаграждения мы не выплачиваем), договор — на
        // ту же сумму.
        $this->assertSame([1020000.0], $invoice->charges()->pluck('price')->map(fn ($p) => (float) $p)->all());
        $this->assertEqualsWithDelta(1020000, $invoice->remaining(), 0.01);

        // За ТС по ссылке не платят никогда (18.11.2026, владелец: «по ссылке ТОЛЬКО за подбор»): ни сама, ни руками.
        $this->sendToManager($deal);
        $invoice = $invoice->fresh();
        $this->assertNull(app(\App\Billing\Acquiring\Actions\EnsurePayLink::class)($invoice));
        try {
            app(\App\Billing\Acquiring\Actions\CreatePayLink::class)($invoice, $this->manager, 100000, \App\Billing\Acquiring\PayerKind::Other, null, $invoice->party->name, null, $invoice->party->email);
            $this->fail('ссылка за ТС заведена');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        // Тот же ИНН второй раз — та же сторона, не дубль.
        $again = app(SetDealPayer::class)($deal->fresh(), $this->manager, ['payer' => 'new', 'kind' => 'company', 'name' => 'Ромашка', 'inn' => '7700000000']);
        $this->assertSame($party->id, $again->id);
        $this->assertSame(1, Party::where('inn', '7700000000')->count());

        // Обратно на менеджера — та же сумма одной строкой, ссылка прежнего плательщика погашена.
        app(SetDealPayer::class)($deal->fresh(), $this->manager, ['payer' => 'manager']);
        $back = $this->sale($deal);
        $this->assertSame($this->manager->fresh()->party_id, $back->party_id);
        $this->assertEqualsWithDelta(1020000, $back->remaining(), 0.01);
        // Выбор «менеджер» держится своей стороной (17.11.2026: по умолчанию подбор платит покупатель).
        $this->assertSame($this->manager->fresh()->party_id, $deal->fresh()->payer_party_id);
    }

    /**
     * У комиссии плательщика нет (18.11.2026, владелец: «плательщик указывается только для выставления договора счёта (ДКП)»;
     * «по ссылке просто почта»): сторона счёта — менеджер, у ссылки ни имени, ни почты, номера и PDF нет, пока не выставили
     * счёт-договор. Подбор всегда от ПРАЙМ — даже с остатком `fee_seller` от прежнего выбора Р.О.С.
     */
    public function test_selection_by_link_is_not_a_document(): void
    {
        $deal = $this->deal(DealScheme::Insurer, 'supplier');
        $invoice = $deal->issuedInvoices()->sole();
        $this->assertSame($this->manager->fresh()->party_id, $invoice->party_id);
        $this->assertFalse($invoice->isDocument());
        $this->assertNull($invoice->number);
        $this->assertNull($invoice->openLink()?->payer_name);
        $this->assertNull($invoice->openLink()?->payer_email);

        $deal->forceFill(['fee_seller' => 'ros'])->save();
        $this->assertSame(\App\Billing\Seller::Prime, $deal->fresh()->feeSeller());
    }

    /**
     * Подбор счётом-договором (27.12.2026): ссылка гаснет и не заводится снова (не заплатили бы дважды), смена суммы держит заказчика,
     * выписка находит счёт по назначению, акт — только после оплаты, чужому ни счёта, ни акта.
     */
    public function test_fee_contract_keeps_link_and_payer_and_is_paid_by_statement(): void
    {
        $deal = $this->deal(DealScheme::Insurer, 'supplier');
        $link = $deal->issuedInvoices()->sole();
        $this->assertNotNull($link->openLink());
        $payer = Party::create(['kind' => 'ip', 'name' => 'Поляков Юрий Александрович', 'inn' => '642203039760', 'ogrn' => '321645100052922', 'legal_address' => 'г. Новоузенск, ул. Гоголя, д. 6']);
        $this->manager->party()->associate($payer)->save();

        $this->actingAs($this->manager)->post('/deals/'.$deal->id.'/invoices/'.$link->id.'/fee-contract', ['payer' => 'party:'.$payer->id])->assertSessionHasNoErrors()->assertRedirect();
        $contract = $this->sale($deal);
        $this->assertTrue($contract->isFeeContract());
        $this->assertNotNull($contract->number);
        // Ссылка остаётся рабочей: способы друг друга не отменяют.
        $this->assertTrue($contract->is($link));
        $this->assertNotNull($contract->openLink());
        $this->assertTrue(PayLink::linkable($contract));

        // Вознаграждение меньше — подбор больше: новый счёт-договор на того же заказчика, прежний аннулирован.
        $deal->fresh()->forceFill(['amount' => $deal->amount + 10000])->save();
        app(SyncDealInvoices::class)($deal->fresh(), $this->admin);
        $next = $this->sale($deal);
        $this->assertNotSame($contract->id, $next->id);
        $this->assertEqualsWithDelta($contract->total + 10000, $next->total, 0.01);
        $this->assertTrue($next->isFeeContract());
        $this->assertSame($payer->id, $next->party_id);
        $this->sendToManager($deal->fresh());
        $next = $next->fresh();
        $this->assertNotNull($next->number);
        $this->actingAs($this->manager)->get('/account/invoices/'.$next->id.'/fee-act')->assertNotFound();

        $tx = Transaction::create(['external_id' => 'fee-1', 'account' => '40702810340000004750', 'booked_at' => now(), 'direction' => 'in', 'amount' => $next->total,
            'counterparty' => 'Поляков Юрий Александрович (ИП)', 'counterparty_inn' => '642203039760', 'purpose' => PaymentQr::purpose($next), 'doc_number' => '15', 'state' => Transaction::UNMATCHED]);
        app(MatchTransaction::class)($tx);
        $this->assertSame(InvoiceState::Paid, $next->fresh()->state);

        $this->actingAs($this->manager)->get('/account/invoices/'.$next->id.'/fee-act')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $act = Message::where('text', 'like', 'Оплата получена%')->get();
        $this->assertCount(1, $act);
        $this->assertSame(['Акт '.$next->fileNo().'.pdf'], $act->first()->files->pluck('name')->all());

        // Оплату поправили — вторых «Оплата получена» и акта нет.
        app(VoidPayment::class)($next->payments()->sole(), $this->admin, 'Исправлено');
        app(RecordPayment::class)($next->fresh(), $this->admin, $next->total, now()->subDay(), PaymentSource::Bank);
        $this->assertSame(1, Message::where('text', 'like', 'Оплата получена%')->count());

        $other = User::create(['name' => 'Пётр Чужой', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->actingAs($other)->get('/account/invoices/'.$next->id.'/fee-act')->assertNotFound();
        $this->actingAs($other)->get('/account/invoices/'.$next->id.'/pdf')->assertNotFound();
    }

    /** ИНН физлица — счёт на ИП; выставление сроков не трогает, другой плательщик — новый номер, наличные закрывают подбор без акта (27.12.2026). */
    public function test_fee_contract_keeps_terms_and_cash_pays_the_fee(): void
    {
        $deal = $this->deal(DealScheme::Insurer, 'supplier');
        $invoice = $deal->issuedInvoices()->sole();
        $person = Party::create(['kind' => 'person', 'name' => 'Поляков Юрий Александрович', 'inn' => '642203039760', 'reg_address' => 'г. Новоузенск']);
        Http::fake();
        $issue = app(IssueFeeContract::class);
        $party = $issue->party($deal, $this->admin, ['payer' => 'new', 'inn' => '642203039760']);
        $this->assertNotSame($person->id, $party->id);
        $this->assertSame(PartyKind::Entrepreneur, $party->kind);
        // Дописанный ОГРН проверяется контрольной суммой: опечатка в счёт не уходит.
        try {
            $issue->party($deal, $this->admin, ['payer' => 'party:'.$party->id, 'gap' => ['ogrn' => '321645100052923']], $party->id);
            $this->fail('ОГРНИП с ошибкой принят');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('gap.ogrn', $e->errors());
        }
        $party->fill(['name' => 'Поляков Юрий Александрович', 'ogrn' => '321645100052922', 'legal_address' => 'г. Новоузенск'])->save();

        // Срок прошёл — счёт-договор просрочку не снимает.
        $due = now()->subDays(3)->toDateString();
        $shown = now()->subDays(17)->startOfSecond();
        $invoice->forceFill(['due_at' => $due, 'overdue_at' => now()->subDays(2), 'shown_at' => $shown])->save();
        $turn = $deal->offer->fresh()->position(Track::Sale)?->only(['stage_id', 'waits_for', 'deadline_at']);
        $contract = $issue($invoice->fresh(), $this->admin, $party->fresh());
        $this->assertTrue($contract->is($invoice));
        $this->assertSame($due, $contract->due_at->toDateString());
        $this->assertNotNull($contract->overdue_at);
        $this->assertEquals($shown, $contract->shown_at);
        $this->assertEquals($turn, $deal->offer->fresh()->position(Track::Sale)?->only(['stage_id', 'waits_for', 'deadline_at']));

        // Тот же плательщик — тот же счёт; другой — новый номер.
        $this->assertSame($contract->number, $issue($contract, $this->admin, $party->fresh())->number);
        $firm = Party::create(['kind' => 'company', 'name' => 'ООО «Ромашка»', 'inn' => '7707083893', 'kpp' => '770701001', 'ogrn' => '1027700132195', 'legal_address' => 'г. Москва']);
        $other = $issue($contract, $this->admin, $firm);
        $this->assertNotNull($other->number);
        $this->assertNotSame($contract->label(), $other->label());
        $this->assertSame($firm->id, $other->party_id);

        // Наличными — деньги на тот же подбор, счёт снова без документа и на менеджера, акта нет.
        app(RecordPayment::class)($other, $this->admin, $other->total, now(), PaymentSource::Cash);
        $paid = $deal->fresh()->issuedInvoices()->sole();
        $this->assertSame(InvoiceState::Paid, $paid->state);
        $this->assertFalse($paid->isFeeContract());
        $this->assertFalse($paid->hasFeeAct());
        $this->assertSame(Party::forUser($this->manager->fresh())->id, $paid->party_id);
        $this->assertSame($paid->party_id, $paid->payments()->sole()->party_id);
        $this->assertSame(0, Message::where('text', 'like', 'Оплата получена%')->whereHas('files')->count());
    }

    /** Выставили счёт-договор, а заплатили по ссылке: подбор закрыт, акта нет, и попытка в банке выставить не мешает (27.12.2026). */
    public function test_link_pays_the_fee_after_fee_contract(): void
    {
        $deal = $this->deal(DealScheme::Insurer, 'supplier');
        $invoice = $deal->issuedInvoices()->sole();
        $link = $invoice->openLink();
        $try = AcquiringPayment::create(['link_id' => $link->id, 'provider' => 'yookassa', 'external_id' => 'late-1', 'amount' => $link->amount, 'status' => 'pending']);
        $party = Party::create(['kind' => 'ip', 'name' => 'Поляков Юрий Александрович', 'inn' => '642203039760', 'ogrn' => '321645100052922', 'legal_address' => 'г. Новоузенск']);
        app(IssueFeeContract::class)($invoice, $this->admin, $party);
        $this->assertSame($link->id, $invoice->fresh()->openLink()?->id);
        app(SettleAcquiring::class)($try, new Checkout('late-1', 'succeeded', $link->amount, $link->amount, 'bank_card', null, 'succeeded', []));
        $paid = $deal->fresh()->issuedInvoices()->sole();
        $this->assertSame(InvoiceState::Paid, $paid->state);
        $this->assertFalse($paid->isFeeContract());
        $this->assertSame(PaymentSource::Acquiring, $paid->payments()->sole()->source);
        $this->assertSame(0, Message::where('text', 'like', 'Оплата получена%')->whereHas('files')->count());
    }

    public function test_paid_invoice_keeps_its_payer(): void
    {
        $deal = $this->managerDeal();
        app(RecordPayment::class)($this->sale($deal), $this->admin, 100000, now(), PaymentSource::Bank);

        $this->expectException(ValidationException::class);
        app(SetDealPayer::class)($deal->fresh(), $this->manager, ['payer' => 'new', 'kind' => 'person', 'name' => 'Пётр Покупаев']);
    }
}
