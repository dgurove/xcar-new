<?php

namespace Tests\Feature;

use App\Billing\Actions\RecordPayment;
use App\Billing\Party;
use App\Billing\PaymentSource;
use App\Billing\Seller;
use App\Notifications\InvoiceNeededNotice;
use App\Notifications\MoneyNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\AssignDealPickup;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Handover;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * АльфаСтрахование (10.10.2026, владелец): забирать — только после оплаты; с НДС покупатель платит ООО «Р.О.С.», оно
 * переводит Альфе — и это нельзя пропустить. Ошибка здесь — машину забрали без денег или деньги Альфы зависли на Р.О.С.
 */
class AlfaPrepayTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private function offer(bool $vat): Offer
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.yookassa.shop_id' => '1', 'xcar.yookassa.secret' => 'test']);
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Менеджер Тест', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'prices_include_vat' => $vat, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());

        return $offer->fresh();
    }

    private function accept(Offer $offer): Deal
    {
        return app(AcceptBid::class)(app(PlaceBid::class)($offer, $this->manager, 1200000), $this->admin, 50000,
            scheme: DealScheme::forOffer($offer), ownerPrice: 900000);
    }

    /** До этапа оплаты: согласие поставщика, «Беру в работу», подтверждение. */
    private function toPayStep(Offer $offer, Deal $deal): void
    {
        $this->supplierTold($offer);
        for ($i = 0; $i < 10 && ! ($o = $offer->fresh())->stage()->isPayStep(); $i++) {
            $stage = $o->stage();
            $exit = $stage->exitsFor(Actor::Manager, $deal)->first(fn ($e) => $e->label === 'Беру в работу');
            $exit
                ? app(TakeExit::class)($o, $exit, Actor::Manager, $this->manager)
                // Реквизиты для счёта — свой тест (`AlfaRequisitesTest`): здесь — «сразу выставил счёт».
                : app(TakeExit::class)($o, $stage->exitsFor(Actor::Staff, $deal)->first(fn ($e) => ! preg_match('/отказ|реквизит/u', mb_strtolower($e->label))), Actor::Staff, $this->admin);
        }
        $this->assertTrue($offer->fresh()->stage()->isPayStep());
    }

    private function exit(Offer $offer, string $label): void
    {
        $o = $offer->fresh();
        $deal = $o->deal()->first();
        $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label && $e->fits($deal));
        $this->assertNotNull($exit, 'на «'.$o->stage()->name.'» нет «'.$label.'»');
        app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
    }

    public function test_with_vat_goes_through_ros_and_pickup_waits_for_payment(): void
    {
        $offer = $this->offer(vat: true);
        $deal = $this->accept($offer);
        $this->assertSame(DealScheme::Ros, $deal->scheme);
        $this->toPayStep($offer, $deal);
        $this->assertFalse($deal->fresh()->mayPickUp());
        $this->assertFalse(Handover::for($deal->fresh())->open);

        // Покупатель указан, а реквизитов Р.О.С. нет (с 19.10.2026 они в конфиге из шаблона ДКП — стираем) — счёта нет,
        // ход наш «Заполните реквизиты Р.О.С.».
        Party::seller(Seller::Ros)->update(['inn' => null, 'bank_name' => null, 'bik' => null, 'account' => null]);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'me'], $this->manager);
        $this->assertSame('ros_requisites', $deal->fresh()->invoiceGap());
        $this->assertSame(WaitsFor::Us, $offer->fresh()->position(Track::Sale)->waits_for);
        Notification::assertSentTo($this->admin, InvoiceNeededNotice::class);

        // Реквизиты заполнили — счёт от Р.О.С., своей нумерацией, без ссылки.
        Party::seller(Seller::Ros)->update(['inn' => '7700000000', 'bank_name' => 'Банк', 'bik' => '044525000', 'account' => '40702810000000000001', 'corr_account' => '30101810000000000000']);
        // Дальше ход менеджера: «Я сам» — физлицо, без паспорта со сканом счёта нет (11.10.2026).
        app(SyncDealInvoices::class)($deal->fresh(), $this->admin);
        $this->assertSame('passport', $deal->fresh()->invoiceGap());
        $this->passportFor($this->manager);
        // У Р.О.С. в счёте за ТС — закупочная, подбор — отдельной ссылкой ПРАЙМ (`Deal::splitsSelection`).
        $invoice = $deal->fresh()->issuedInvoices()->where('kind', \App\Billing\ChargeKind::Sale)->sole();
        $this->assertSame(Seller::Ros, $invoice->seller);
        // Номер — при отправке менеджеру (16.11.2026), своей нумерацией Р.О.С.
        $this->assertNull($invoice->number);
        $this->sendToManager($deal);
        $invoice = $invoice->fresh();
        $this->assertSame(1, $invoice->number);
        $this->assertNull($invoice->openLink());

        // «Поступило» на Р.О.С. — громко сотрудникам, сделка на нашем переводе Альфе, забирать всё ещё рано.
        app(RecordPayment::class)($invoice->fresh(), $this->admin, (float) $invoice->fresh()->remaining(), now(), PaymentSource::Bank);
        Notification::assertSentTo($this->admin, MoneyNotice::class, fn (MoneyNotice $n) => str_contains($n->title(), 'с Р.О.С.') && $n->important());
        $this->assertSame('Перевод поставщику', $offer->fresh()->stage()->name);
        $this->assertFalse($deal->fresh()->mayPickUp());

        $this->exit($offer, 'Переведено поставщику');
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $this->exit($offer, 'Оплата получена');
        $this->assertNotNull($deal->fresh()->prepaid_at);
        $this->assertTrue($deal->fresh()->mayPickUp());
    }

    public function test_without_vat_buyer_pays_alfa_directly(): void
    {
        $offer = $this->offer(vat: false);
        $deal = $this->accept($offer);
        $this->assertSame(DealScheme::Insurer, $deal->scheme);
        $this->toPayStep($offer, $deal);

        // Подбор — ПРАЙМ со ссылкой; покупатель платит Альфе сам, перевода с Р.О.С. нет.
        $this->sendToManager($deal);
        $selection = $deal->fresh()->issuedInvoices()->sole();
        $this->assertSame(Seller::Prime, $selection->seller);
        $this->assertNotNull($selection->openLink());
        $this->assertFalse($deal->fresh()->mayPickUp());

        $this->exit($offer, 'Оплатил, документ приложен');
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $this->exit($offer, 'Оплата получена');
        $this->assertTrue($deal->fresh()->mayPickUp());
    }

    /**
     * «Страховой напрямую» (18.10.2026, прогон): оплата нашего подбора не двигает шаг оплаты — Альфе ещё не платили; шаг
     * идёт по платёжке менеджера, а сделку без «Забрал» менеджер не закрывает.
     */
    public function test_direct_payment_waits_for_slip_not_selection(): void
    {
        $offer = $this->offer(vat: false);
        $deal = $this->accept($offer);
        // Счёт Альфы уже показан менеджеру: иначе на «Оплате счёта» ход наш — «Показать счёт» (`EnterStage` `$noBill`, 10.12.2026).
        \App\Offers\SupplierInvoice::mark($offer->addMedia(UploadedFile::fake()->create('schet.pdf', 10, 'application/pdf'))->toMediaCollection('papers'));
        $this->toPayStep($offer, $deal);
        $this->assertTrue($deal->fresh()->paysSupplierOn($offer->fresh()->stage()));
        // Город подписания — до документа об оплате (25.11.2026).
        $deal->forceFill(['signing_settlement_id' => \App\Cars\Settlement::create(['name' => 'Белгород', 'type' => 'г', 'region_code' => '31', 'rank' => 1])->id])->save();

        // Подбор оплачен по ссылке — шаг на месте, ход менеджера, вывоз закрыт.
        $selection = $deal->fresh()->issuedInvoices()->sole();
        app(RecordPayment::class)($selection->fresh(), $this->admin, (float) $selection->total, now(), PaymentSource::Acquiring);
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);
        $this->assertNotSame(WaitsFor::Us, $offer->fresh()->position(Track::Sale)->waits_for);
        $this->assertFalse($deal->fresh()->mayPickUp());

        // Платёжка Альфе — ответом на просьбу шага.
        $requirement = $deal->fresh()->openRequirement()->firstOrFail();
        $requirement->addMedia(UploadedFile::fake()->create('pp.pdf', 10, 'application/pdf'))->toMediaCollection('files');
        $slip = $offer->fresh()->stage()->payExit($deal->fresh());
        app(AnswerRequirement::class)($requirement->fresh(), $slip, $this->manager);
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);

        $this->exit($offer, 'Оплата получена');
        $this->assertTrue($deal->fresh()->mayPickUp());

        // Оплату получили — Альфа готовит договор (подписание, 11.11.2026); машину забирает менеджер и ещё не забрал — не закрыть.
        $this->assertSame('Подготовка договора', $offer->fresh()->stage()->name);
        app(AssignDealPickup::class)($offer->fresh(), $deal->fresh(), 'manager', $this->admin);
        $this->assertSame('Сначала нужно отметить «Автомобиль забрал»', $deal->fresh()->closeBlocker());
        // Подписание в Белгороде — без записи (25.11.2026): «Договор готов» сразу на «Подписание»; закрыть сделку «Договор подписан»
        // нельзя, пока не забрал.
        $this->exit($offer, 'Договор готов');
        $this->assertSame('Подписание', $offer->fresh()->stage()->name);
        $requirement = $deal->fresh()->openRequirement()->firstOrFail();
        $close = $offer->fresh()->stage()->exitsFor(Actor::Manager, $deal->fresh())->first(fn ($e) => $e->label === 'Договор подписан');
        $this->expectException(ValidationException::class);
        app(AnswerRequirement::class)($requirement->fresh(), $close, $this->manager);
    }

    /** ПРАЙМ у Альфы (18.10.2026): деньги за ТС пришли ПРАЙМ — сначала наш перевод поставщику, потом его подтверждение. */
    public function test_prime_transfers_to_supplier(): void
    {
        $offer = $this->offer(vat: false);
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer, $this->manager, 1200000), $this->admin, 50000, scheme: DealScheme::Prime);
        $this->assertSame(DealScheme::Prime, $deal->scheme);
        $this->toPayStep($offer, $deal);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'me'], $this->manager);
        $this->passportFor($this->manager);
        $invoice = $deal->fresh()->issuedInvoices()->sole();
        $this->assertSame(Seller::Prime, $invoice->seller);

        app(RecordPayment::class)($invoice->fresh(), $this->admin, (float) $invoice->fresh()->remaining(), now(), PaymentSource::Bank);
        $this->assertSame('Перевод поставщику', $offer->fresh()->stage()->name);
        Notification::assertSentTo($this->admin, MoneyNotice::class, fn (MoneyNotice $n) => str_contains($n->title(), 'с ПРАЙМ'));
        $this->assertFalse($deal->fresh()->mayPickUp());
        $this->exit($offer, 'Переведено поставщику');
        $this->exit($offer, 'Оплата получена');
        $this->assertTrue($deal->fresh()->mayPickUp());
    }

    /**
     * Р.О.С. по умолчанию — у предложения с НДС; без НДС его можно выбрать, но с переспросом (18.10.2026 без НДС на Р.О.С.
     * было «ошибкой»; 12.11.2026 владелец: «либо прайм, либо рос — в любом случае»).
     */
    public function test_ros_only_with_vat(): void
    {
        $offer = $this->offer(vat: false);
        $this->assertSame(DealScheme::Insurer, DealScheme::forOffer($offer));
        $this->assertStringContainsString('без НДС', DealScheme::unusual($offer, DealScheme::Ros));
        $offer->forceFill(['prices_include_vat' => true])->save();
        $this->assertSame(DealScheme::Ros, DealScheme::forOffer($offer->fresh()));
        $this->assertNull(DealScheme::unusual($offer->fresh(), DealScheme::Ros));
    }
}
