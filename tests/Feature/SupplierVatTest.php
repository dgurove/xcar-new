<?php

namespace Tests\Feature;

use App\Billing\ChargeKind;
use App\Billing\InvoiceState;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\SupplierVat;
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
 * НДС в счёте за ТС — как у того, у кого забираем машину (20.11.2026, бухгалтер): разбор писем и документов поставщика, ставка
 * договора по схеме, подбор отдельным счётом при другой ставке. Ошибка молчалива и дорога: не тот НДС в счёте.
 */
class SupplierVatTest extends TestCase
{
    use RefreshDatabase;

    public function test_parses_supplier_vat_from_real_wording(): void
    {
        $cases = [
            'Просьба прислать реквизиты для выставления счета. Без НДС.' => 0,
            'Просьба прислать реквизиты для выставления счета. C НДС.' => 22, // латинская C
            'Вывоз ГОТС. Сделка НДС не облагается.' => 0,
            // Назначение платежа договора комиссии Совкомбанка — про перевод, не про НДС собственника (08.12.2026, подписанные ДКП — 22 %).
            'в назначении платежа указывать: «Оплата за поврежденное ТС, по договору комиссии № 511631/2026. НДС не облагается», в течении 3 (трех) рабочих дней' => null,
            // Скан без открывающей кавычки (1010580/2026): назначение платежа всё равно не ставка.
            'в назначении платежа указывать: Оплата за поврежденное ТС SСА№А R, по договору комиссии № 1010580/2026. НДС не облагается», в течении 3 (трех) рабочих дней' => null,
            'в назначении платежа указывать: «Оплата за ТС по договору комиссии № 1/2026, в т.ч. НДС 22%»' => 22,
            'в назначении платежа указывать: «Оплата за поврежденное ТС по договору комиссии № 2/2026. НДС исчисляется по ставке 22%»' => 22,
            '260 000,00 рублей 00 копеек, в т.ч. НДС 22% - 46 852,5 руб.' => 22,
            'Триста тридцать три тысячи рублей. В том числе НДС 22% - 60 049,18 руб.' => 22,
            'В т.ч. НДС 22% Итого. В том числе НДС 22% - 0,00 руб.' => 0,
            'Всего к оплате, в т.ч. НДС 34 348,13 руб. (22%)' => 22,
            'НДС не облагается на основании применения упрощённой системы налогообложения' => 0,
            'Цена 1 000 000 руб., в т.ч. НДС 7%' => 7,
            'Добрый день, машину заберём завтра' => null,
            'Заказ-наряд № 12, работы, в т.ч. НДС 20% - 1 200,00' => null,
            'ООО «ПРАЙМ», ИНН 5007110932, в том числе НДС 5 %: 12 648,57' => null,
            // 07.12.2026: мы комиссионер или покупатель — документ поставщика; мы продавец или поставщик — наш.
            'Комиссионер: ООО «ПРАЙМ», ИНН 5007110932. Цена 500 000 руб., в т.ч. НДС 22% - 90 163,93 руб.' => 22,
            'Покупатель: ООО «Р.О.С.», ИНН 9704056013. Оплата за поврежденное ТС, в т.ч. НДС 22% - 60 049,18 руб.' => 22,
            'Поставщик: ООО «ПРАЙМ», ИНН 5007110932, Покупатель: Иванов. В том числе НДС 5 %: 12 648,57' => null,
            // ДКП в две колонки после распознавания — одной строкой: роль по ближайшей подписи (08.12.2026).
            'Продавец: АО «АльфаСтрахование», ИНН 7713056834 Покупатель: ООО «Р.О.С.», ИНН 9704056013 Цена 1 000 000 руб., в т.ч. НДС 22% - 180 327,87 руб.' => 22,
            'Индивидуальный предприниматель Петров П. П., ИНН 772800000000, УСН' => 0,
            // Роль сразу за именем в преамбуле: наш ДКП покупателю — мимо, ДКП собственника нам — его ставка.
            'Общество с ограниченной ответственностью «Прайм», именуемое в дальнейшем «Продавец», и ООО «Вирджин Трак», именуемое «Покупатель». Цена 1 140 000 руб., в том числе НДС 22 % 205 573 руб.' => null,
            'ООО «Автолайф», именуемое в дальнейшем «Продавец», с одной стороны, и Общество с ограниченной ответственностью «Прайм», именуемое в дальнейшем «Покупатель». Цена 450 000 руб., в том числе НДС 22 % — 81 147,54 руб.' => 22,
        ];
        foreach ($cases as $text => $rate) {
            $this->assertSame($rate, SupplierVat::fromText($text), $text);
        }
    }

    /** Тип собственника — подсказкой (07.12.2026): Мигторг «Собственник ЮЛ/ФЛ», слабее письма, сильнее вендора, руками — не трогает. */
    public function test_owner_type_from_migtorg_is_weaker_than_letter(): void
    {
        $this->assertSame('company', \App\Offers\Migtorg::ownerOf('<p>Комиссия&nbsp;включена.<strong>Собственник ЮЛ.</strong>'));
        $this->assertSame('person', \App\Offers\Migtorg::ownerOf('Собственник Фл.'));
        $this->assertSame('ip', \App\Offers\Migtorg::ownerOf('Собственник ИП'));
        $this->assertNull(\App\Offers\Migtorg::ownerOf('Возможны скрытые повреждения'));
        $this->assertSame('company', \App\Offers\Migtorg::row(['id' => 1, 'description' => 'Собственник ЮЛ.', 'lot' => []])['data']['owner']);

        $vendor = Vendor::create(['name' => 'Альфа ЮЛ']);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000]);
        \Illuminate\Support\Facades\DB::table('migtorg_lots')->insert(['id' => 77, 'claim_ref' => 'X', 'title' => 'X', 'seen_at' => now(), 'offer_id' => $offer->id,
            'data' => json_encode(['lot' => [], 'owner' => 'company'])]);
        $this->assertTrue(SupplierVat::onOwner($offer->fresh()));
        $offer = $offer->fresh();
        $this->assertSame(22, $offer->supplier_vat);
        $this->assertSame('owner', $offer->supplier_vat_source);
        // 28.12.2026, владелец: «по собственнику» непонятно — в «Истории» кто собственник, в «Ценах» ничего.
        $this->assertSame('НДС поставщика, собственник юрлицо', $offer->events()->reorder('id', 'desc')->get()->pluck('payload.why')->filter()->first());
        $this->assertStringNotContainsString('собственник', view('admin.offers.fields.vat-check', ['offer' => $offer])->render());
        $this->assertSame("Описание лота на Мигторге: собственник ЮЛ, значит скорее с НДС 22\u{00A0}%", SupplierVat::hint($offer)['text']);

        SupplierVat::put($offer, 0, 'letter', null, now());
        $this->assertFalse(SupplierVat::onOwner($offer->fresh()));
        $this->assertSame(0, $offer->fresh()->supplier_vat);
        $offer->fresh()->forceFill(['supplier_vat_source' => 'human'])->save();
        $this->assertNull(SupplierVat::hint($offer->fresh()));
    }

    public function test_only_sale_documents_count(): void
    {
        $this->assertTrue(SupplierVat::saleDocument('Счет на оплату № 5. Оплата за поврежденное ТС RENAULT DUSTER, в т.ч. НДС 22%'));
        $this->assertTrue(SupplierVat::saleDocument('ДОГОВОР КОМИССИИ № 511631/2026. НДС не облагается'));
        $this->assertFalse(SupplierVat::saleDocument('Соглашение: 209 524,00 рубля с учетом НДС 22%, выплачивается в составе страхового возмещения'));
        $this->assertFalse(SupplierVat::saleDocument('Односторонний абандон, договор купли-продажи предмета лизинга, в том числе НДС 22% в размере 64 136,49'));
    }

    /** «с НДС» / «без НДС» у цены — за ставкой, меткой не пишется; грузовым Альфы 22 % по вендору, легковым — нет; письмо перебивает умолчание (20.11.2026). */
    public function test_tag_follows_rate_and_heavy_default(): void
    {
        $alfa = Vendor::create(['name' => 'Альфа тест', 'supplier_vat_heavy' => 22]);
        $truck = Offer::create(['vendor_id' => $alfa->id, 'claim_ref' => '0790/046/11111/26', 'vehicle_category' => \App\Cars\Category::Truck]);
        $car = Offer::create(['vendor_id' => $alfa->id, 'claim_ref' => '0790/046/22222/26', 'vehicle_category' => \App\Cars\Category::Passenger]);
        $this->assertSame(22, $truck->fresh()->supplier_vat);
        $this->assertSame('vendor', $truck->fresh()->supplier_vat_source);
        $this->assertSame("с\u{00A0}НДС", $truck->fresh()->vatWord());
        $this->assertNotContains('С НДС', $truck->fresh()->tags ?? []);
        $this->assertTrue($truck->fresh()->prices_include_vat);
        $this->assertNull($car->fresh()->supplier_vat);
        $this->assertNull($car->fresh()->vatWord());

        // Альфа написала «Без НДС» — ставка 0, метка снялась; смена типа ТС письмо не перебивает.
        SupplierVat::put($truck->fresh(), 0, 'letter', null, now());
        $this->assertSame(0, $truck->fresh()->supplier_vat);
        $this->assertSame("без\u{00A0}НДС", $truck->fresh()->vatWord());
        $t = $truck->fresh();
        $t->vehicle_category = \App\Cars\Category::Special;
        $t->save();
        $this->assertSame(0, $truck->fresh()->supplier_vat);

        // Легковой стал грузовым (марку вписали позже) — умолчание по вендору.
        $c = $car->fresh();
        $c->vehicle_category = \App\Cars\Category::Truck;
        $c->save();
        $this->assertSame(22, $car->fresh()->supplier_vat);
    }

    /** Альфа: «НДС поставщика» 22 % — сделка через Р.О.С., убрали — снова напрямую Альфе по её счёту (20.11.2026, владелец). */
    /**
     * Письмо поставщика «C НДС» / «Без НДС» — схема за ним, как при правке руками (08.12.2026, владелец); тип собственника в идущей сделке
     * ставку не меняет — подсказка.
     */
    public function test_scheme_follows_letter_vat_but_not_owner_hint(): void
    {
        Notification::fake();
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        \App\Billing\Party::seller(\App\Billing\Seller::Ros);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1000000), $admin, scheme: DealScheme::Insurer);

        // Тип собственника ЮЛ с Мигторга — в идущей сделке ни ставки, ни схемы.
        \Illuminate\Support\Facades\DB::table('migtorg_lots')->insert(['id' => 78, 'claim_ref' => 'X', 'title' => 'X', 'seen_at' => now(), 'offer_id' => $offer->id,
            'data' => json_encode(['lot' => [], 'owner' => 'company'])]);
        $this->assertFalse(SupplierVat::onOwner($offer->fresh()));
        $this->assertNull($offer->fresh()->supplier_vat);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());

        // Ночной прогон (без пользователя) ставку пишет, схему — нет.
        SupplierVat::put($offer->fresh(), 22, 'document', null, now()->subDay());
        $this->assertSame(22, $offer->fresh()->supplier_vat);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());
        SupplierVat::put($offer->fresh(), 0, 'document', null, now()->subDay()->addMinute());

        // Живое письмо «C НДС» (`onLetter` — от системы) — Р.О.С. с пометкой в «Истории»; потом «Без НДС» — снова «Напрямую».
        SupplierVat::put($offer->fresh(), 22, 'letter', null, now(), \App\Billing\Robot::user());
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf());
        $history = $offer->fresh()->events()->get()->map(fn ($e) => json_encode($e->payload, JSON_UNESCAPED_UNICODE))->implode(' ');
        $this->assertStringContainsString('по письму поставщика', $history);
        SupplierVat::put($offer->fresh(), 0, 'letter', null, now()->addMinute(), \App\Billing\Robot::user());
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());
    }

    public function test_alfa_scheme_follows_supplier_vat_both_ways(): void
    {
        Notification::fake();
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        \App\Billing\Party::seller(\App\Billing\Seller::Ros);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1000000), $admin, scheme: DealScheme::Insurer);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());

        app(\App\Offers\Actions\UpdateOffer::class)($offer->fresh(), ['supplier_vat' => 22, 'supplier_vat_source' => 'human'], $admin);
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf());
        $this->assertSame("с\u{00A0}НДС", $offer->fresh()->vatWord());

        app(\App\Offers\Actions\UpdateOffer::class)($offer->fresh(), ['supplier_vat' => 0, 'supplier_vat_source' => 'human'], $admin);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());
        $this->assertSame("без\u{00A0}НДС", $offer->fresh()->vatWord());
        // Руками схему Р.О.С. → «напрямую» — НДС снимается тоже.
        app(\App\Offers\Actions\ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $admin);
        $this->assertSame(22, $offer->fresh()->supplier_vat);
        app(\App\Offers\Actions\ChangeDealScheme::class)($deal->fresh(), DealScheme::Insurer, $admin);
        $this->assertSame(0, $offer->fresh()->supplier_vat);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());
        $history = $offer->fresh()->events()->get()->map(fn ($e) => json_encode($e->payload, JSON_UNESCAPED_UNICODE))->implode(' ');
        $this->assertStringContainsString('Схема', $history);
    }

    private function deal(?int $supplierVat): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Тужиков Евгений', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'supplier_vat' => $supplierVat])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1050000), $admin, 30000, scheme: DealScheme::Prime);
        app(TakeExit::class)($offer->fresh(), $offer->fresh()->position(Track::Sale)->stage->exits->firstWhere('label', 'Автомобиль забрал'), Actor::Manager, $manager);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Покупаев Пётр Петрович', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $manager);
        $this->passportFor($deal->fresh()->contract->buyer);

        return $deal->fresh();
    }

    private function live(Deal $deal, ChargeKind $kind)
    {
        return $deal->fresh()->issuedInvoices()->where('kind', $kind)->where('state', '!=', InvoiceState::Void)->get();
    }

    /** Подбор в счёте за ТС по умолчанию при любой ставке; ссылкой — сколько не легло в счёт (`car_price`, 25.11.2026; до того переключателем). */
    public function test_selection_in_car_invoice_by_default_and_apart_by_choice(): void
    {
        $deal = $this->deal(22);
        $this->assertSame(22, $deal->contract->vatRate());
        $sale = $this->live($deal, ChargeKind::Sale)->sole();
        $this->assertSame(22, $sale->vat_rate);
        $this->assertEquals(1050000 - 30000, $sale->total, 'по умолчанию — одна сумма');
        $this->assertCount(0, $this->live($deal, ChargeKind::Selection));

        $admin = User::where('phone', '79000000001')->firstOrFail();
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal->fresh(), $admin, 30000, carPrice: 944000, setCarPrice: true);
        $this->assertEquals(944000, $this->live($deal, ChargeKind::Sale)->sole()->total, 'счёт за ТС — на закупочную');
        $this->assertSame(944000, $deal->fresh()->contract->price);
        $fee = $this->live($deal, ChargeKind::Selection)->sole();
        $this->assertEquals(1050000 - 30000 - 944000, $fee->total, 'подбор — остаток, своим счётом');
        $this->assertSame(5, $fee->vatRate());

        app(\App\Offers\Actions\UpdateDealMoney::class)($deal->fresh(), $admin, 30000, carPrice: 1050000 - 30000, setCarPrice: true);
        $this->assertNull($deal->fresh()->contract->car_price, 'всё в счёте — умолчание ПРАЙМ');
        $this->assertEquals(1050000 - 30000, $this->live($deal, ChargeKind::Sale)->sole()->total);
        $this->assertCount(0, $this->live($deal, ChargeKind::Selection), 'ссылка подбора погашена');
    }

    /**
     * Группа «Счёт и подбор» (25.11.2026): одна «Отправить» — оба у менеджера; «Оплата получена…» — одна оплата за раз, за что и как;
     * вписанную руками правят (прежняя гаснет, новая встаёт) и удаляют; «Отозвать» — оба.
     */
    public function test_bills_pair_send_pay_edit_delete_recall(): void
    {
        $deal = $this->deal(22);
        $admin = User::where('phone', '79000000001')->firstOrFail();
        // Оплату подбора отмечает только принимающий её (08.12.2026, `FeeTakers`): этот админ — он.
        \App\Offers\TabOwner::create(['preset' => \App\Offers\Responsibility::FEE_TAKER, 'user_id' => $admin->id, 'scope' => 'all', 'notify' => false]);
        \App\Offers\TabOwner::forget();
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal->fresh(), $admin, 30000, carPrice: 944000, setCarPrice: true);
        $crm = fn (string $p) => \App\Support\Surface::Crm->url('/work/deals/'.$deal->id.$p);
        $sale = $this->live($deal, ChargeKind::Sale)->sole();
        $fee = $this->live($deal, ChargeKind::Selection)->sole();

        // Реквизиты покупателя не проверены — счёт не уходит (26.11.2026, `CheckBuyer`); проверили — уходит.
        $this->assertTrue(\App\Offers\DealContract::for($deal->fresh())->needsBuyerCheck());
        $this->actingAs($admin)->post($crm('/bills/send'))->assertSessionHasErrors('buyer');
        $this->assertNull($sale->fresh()->shown_at);
        \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $admin);
        $this->actingAs($admin)->post($crm('/bills/send'))->assertRedirect();
        $this->assertNotNull($sale->fresh()->shown_at);
        $this->assertNotNull($fee->fresh()->shown_at);

        $this->actingAs($admin)->post($crm('/bills/paid'), ['for' => 'sale', 'source' => 'cash', 'amount' => '100 000'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post($crm('/bills/paid'), ['for' => 'selection', 'source' => 'cash', 'amount' => '999 999'])->assertSessionHasErrors('amount');
        $this->assertEquals(100000, $sale->fresh()->paid);
        $payment = $sale->fresh()->payments->sole();
        $this->assertSame(\App\Billing\PaymentSource::Cash, $payment->source);

        // Правка: та же оплата — уже за подбор и безналом.
        $this->actingAs($admin)->put($crm('/payments/'.$payment->id), ['for' => 'selection', 'source' => 'bank', 'amount' => '20 000'])->assertSessionHasNoErrors();
        $this->assertEquals(0, $sale->fresh()->paid);
        $this->assertEquals(20000, $fee->fresh()->paid);
        $moved = $fee->fresh()->payments->sole();
        $this->assertNotNull($payment->fresh()->voided_at);
        $this->actingAs($admin)->delete($crm('/payments/'.$moved->id))->assertRedirect();
        $this->assertEquals(0, $fee->fresh()->paid);

        $this->actingAs($admin)->post($crm('/bills/recall'))->assertRedirect();
        $this->assertNull($sale->fresh()->shown_at);
        $this->assertNull($fee->fresh()->shown_at);
    }

    /** Тот же менеджер снова (переприём после оплаты, 25.11.2026): оплаченный счёт за ТС — этой же сделке, второй не выставляется. */
    public function test_same_manager_reaccept_keeps_paid_invoice(): void
    {
        $deal = $this->deal(22);
        $admin = User::where('phone', '79000000001')->firstOrFail();
        $sale = $this->live($deal, ChargeKind::Sale)->sole();
        app(\App\Billing\Actions\RecordPayment::class)($sale, $admin, 100000, now(), \App\Billing\PaymentSource::Bank);

        $again = app(\App\Offers\Actions\Give::class)(new \App\Offers\Giving($deal->offer->fresh(), $deal->buyer, amount: 1050000, scheme: DealScheme::Prime, commission: 30000), $admin);

        $this->assertNotSame($deal->id, $again->id);
        $this->assertSame($again->id, $sale->fresh()->deal_id, 'оплаченный счёт — новой сделке');
        $this->assertCount(1, $this->live($again, ChargeKind::Sale), 'второго счёта за ТС нет');
    }

    public function test_unknown_supplier_vat_is_without_vat_and_one_invoice(): void
    {
        $deal = $this->deal(null);
        $this->assertSame(0, $deal->contract->vatRate());
        $this->assertSame('НДС поставщика не указан', $deal->contract->vatSource());
        $this->assertNull($this->live($deal, ChargeKind::Sale)->sole()->vat_rate);
        $this->assertCount(0, $this->live($deal, ChargeKind::Selection));
    }

    public function test_same_rate_keeps_one_line(): void
    {
        $deal = $this->deal(5);
        $this->assertEquals(1050000 - 30000, $this->live($deal, ChargeKind::Sale)->sole()->total);
        $this->assertCount(0, $this->live($deal, ChargeKind::Selection));
    }

    public function test_letter_moves_unpaid_invoice_but_not_human_choice(): void
    {
        $deal = $this->deal(null);
        $offer = $deal->offer->fresh();
        $this->assertTrue(SupplierVat::put($offer, 22, 'letter', null, now()));
        $this->assertSame(22, $this->live($deal, ChargeKind::Sale)->sole()->vat_rate);

        $offer->fresh()->forceFill(['supplier_vat' => 0, 'supplier_vat_source' => 'human'])->save();
        $this->assertFalse(SupplierVat::put($offer->fresh(), 22, 'document', null, now()->addDay()));
        $this->assertSame(0, $offer->fresh()->supplier_vat);
    }

    /**
     * 1010580/2026 (21.12.2026): при принятии выбрали 22 %, скан договора комиссии сказал «без НДС», а собственник — организация.
     * Ставка и счёт остаются, в сделке вопрос; ответ — выбор человека. Без противоречия «без НДС» перебивает, помнит прежние 22 %,
     * «Вернуть» возвращает и счёт.
     */
    public function test_scan_without_vat_asks_against_company_owner_and_restore_undoes(): void
    {
        $deal = $this->deal(null);
        $admin = User::where('phone', '79000000001')->firstOrFail();
        $offer = $deal->offer->fresh();
        $this->travel(-1)->days();
        SupplierVat::decide($offer, 22, $admin, 'При принятии подтверждения');
        $this->travelBack();
        $this->assertSame(22, $this->live($deal, ChargeKind::Sale)->sole()->vat_rate);
        $owner = \App\Billing\Party::create(['kind' => \App\Billing\PartyKind::Company, 'name' => 'ООО «М-ГРУПП»', 'inn' => '7700000000']);
        $deal->contract->update(['seller_party_id' => $owner->id]);

        $proof = ['quote' => 'Сделка НДС не облагается', 'file' => 'Дк-и-акт.pdf', 'href' => '/files/1'];
        $this->assertFalse(SupplierVat::put($offer->fresh(), 0, 'document', null, now(), \App\Billing\Robot::user(), proof: $proof));
        $offer = $offer->fresh();
        $this->assertSame(22, $offer->supplier_vat, 'собственник — организация: ставку не меняем');
        $this->assertSame(0, $offer->supplier_vat_ask['rate']);
        $this->assertStringContainsString('М-ГРУПП', $offer->supplier_vat_ask['why']);
        $this->assertSame(22, $this->live($deal, ChargeKind::Sale)->sole()->vat_rate, 'счёт не тронут');
        // Тот же документ — второй раз не спрашиваем.
        $notes = fn () => $offer->events()->where('payload->text', 'like', '%Ставку не меняли%')->count();
        SupplierVat::put($offer->fresh(), 0, 'document', null, \Illuminate\Support\Carbon::parse($offer->supplier_vat_ask['at']), \App\Billing\Robot::user(), proof: $proof);
        $this->assertSame(1, $notes());

        SupplierVat::decide($offer->fresh(), 0, $admin, 'Ответ на «без НДС» поставщика');
        $this->assertNull($offer->fresh()->supplier_vat_ask);
        $this->assertNull($this->live($deal, ChargeKind::Sale)->sole()->vat_rate);

        // Без противоречия (собственник — физлицо): «без НДС» перебивает 22 %, помнит, чей выбор, «Вернуть» — назад.
        $owner->update(['kind' => \App\Billing\PartyKind::Person]);
        $this->travel(-1)->minutes();
        SupplierVat::decide($offer->fresh(), 22, $admin, 'При принятии подтверждения');
        $this->travelBack();
        $this->assertSame(22, $this->live($deal, ChargeKind::Sale)->sole()->vat_rate);
        $this->assertTrue(SupplierVat::put($offer->fresh(), 0, 'document', null, now()->addMinute(), \App\Billing\Robot::user(), proof: $proof));
        $offer = $offer->fresh();
        $this->assertSame(0, $offer->supplier_vat);
        $this->assertSame(22, $offer->supplier_vat_proof['was']['rate']);
        $this->assertStringContainsString('Владелец', $offer->supplier_vat_proof['was']['who']);
        $this->assertSame('Дк-и-акт.pdf', $offer->supplier_vat_proof['file']);
        SupplierVat::decide($offer, 22, $admin, 'Вернули ставку');
        $this->assertSame(22, $offer->fresh()->supplier_vat);
        $this->assertNull($offer->fresh()->supplier_vat_proof);
        $this->assertSame(22, $this->live($deal, ChargeKind::Sale)->sole()->vat_rate);
    }
}
