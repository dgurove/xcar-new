<?php

namespace Tests\Feature;

use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PartyRules;
use App\Billing\Seller;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\ChangeDealScheme;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\UpdateOffer;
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
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * «Через Р.О.С.» (17.11.2026, владелец: «машина от Альфы с НДС — платёж от ООО «Р.О.С.», покупатель платит Р.О.С.; как это
 * указать в CRM — не понял»): схема идёт за «С НДС» сама, наше юрлицо покупателем не вписать, вписанное снимается переводом.
 */
class RosSchemeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private function deal(bool $vat = false): Deal
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00861/26', 'floor_price' => 900000, 'asking_price' => 1100000,
            'prices_include_vat' => $vat, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());

        return app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1150000), $this->admin, scheme: DealScheme::Insurer)->fresh();
    }

    public function test_scheme_follows_vat(): void
    {
        $deal = $this->deal();
        $this->assertSame(DealScheme::Insurer, $deal->schemeOf());

        app(UpdateOffer::class)($deal->offer->fresh(), ['prices_include_vat' => true], $this->admin);
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf(), 'с НДС — через Р.О.С.');

        app(UpdateOffer::class)($deal->offer->fresh(), ['prices_include_vat' => false], $this->admin);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf(), 'без НДС — снова напрямую');
    }

    /** Ушли с Р.О.С. на «Напрямую» (12.12.2026, ГАЗ 2824NE: Альфа выставила счёт покупателю) — неоплаченный счёт Р.О.С. за ТС гаснет. */
    public function test_leaving_ros_voids_car_invoice(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $party = Party::forUser($deal->buyer);
        $invoice = app(\App\Billing\Actions\IssueInvoice::class)($party, $this->admin, 'issued', \App\Billing\ChargeKind::Sale, null,
            lines: [['title' => 'ТС', 'qty' => 1, 'unit' => 'pc', 'price' => 900000.0, 'kind' => \App\Billing\ChargeKind::Sale->value]], dealId: $deal->id, offerId: $deal->offer_id, seller: Seller::Ros);

        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Insurer, $this->admin);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());
        $this->assertSame(\App\Billing\InvoiceState::Void, $invoice->fresh()->state);
    }

    /**
     * Слово поставщика «без НДС» сильнее «С НДС» при принятии (12.12.2026, ГАЗ 2824NE); ручной «без НДС» письмо «С НДС» не перебивает
     * (напрямую с НДС — норма); после оплаты поставщику схема сама не меняется — тревога.
     */
    public function test_supplier_no_vat_beats_human_choice(): void
    {
        $deal = $this->deal();
        $offer = $deal->offer->fresh();
        app(UpdateOffer::class)($offer, ['supplier_vat' => 22, 'supplier_vat_source' => 'human', 'supplier_vat_at' => now()->subDay()], $this->admin);
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf());

        \App\Offers\SupplierVat::put($offer->fresh(), 0, 'letter', null, now(), \App\Billing\Robot::user());
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf(), 'Альфа пишет «без НДС» — напрямую');
        $this->assertSame('letter', $offer->fresh()->supplier_vat_source);

        // Ручной «без НДС» — письмо «С НДС» не перебивает.
        app(UpdateOffer::class)($offer->fresh(), ['supplier_vat' => 0, 'supplier_vat_source' => 'human', 'supplier_vat_at' => now()], $this->admin);
        \App\Offers\SupplierVat::put($offer->fresh(), 22, 'letter', null, now()->addMinute(), \App\Billing\Robot::user());
        $this->assertSame(0, $offer->fresh()->supplier_vat);
        $this->assertSame(DealScheme::Insurer, $deal->fresh()->schemeOf());

        // Распознанный скан: «НДС 22 % - О,00 (Ноль рублей…)» — без НДС.
        $this->assertSame(0, \App\Offers\SupplierVat::fromText('ДКП: в том числе НДС 22 % - О,00 (Ноль рублей 00 копеек)'));
    }

    public function test_paid_supplier_keeps_scheme_quietly(): void
    {
        $deal = $this->deal();
        $offer = $deal->offer->fresh();
        app(UpdateOffer::class)($offer, ['supplier_vat' => 22, 'supplier_vat_source' => 'human', 'supplier_vat_at' => now()->subDay()], $this->admin);
        $deal->fresh()->forceFill(['supplier_paid_at' => now()])->save();

        \App\Offers\SupplierVat::put($offer->fresh(), 0, 'letter', null, now(), \App\Billing\Robot::user());
        $deal = $deal->fresh();
        $this->assertSame(DealScheme::Ros, $deal->schemeOf(), 'поставщику платили — сама не меняется');
        // Без красного и уведомлений — строкой в «Историю», один раз (владелец: «зачем такие скримеры»).
        $notes = fn () => $offer->events()->where('payload->text', 'like', '%без НДС, сделка через Р.О.С.%')->count();
        $this->assertSame(1, $notes());
        \App\Offers\Actions\SchemeFollowsVat::note($deal, (string) $deal->scheme_alert);
        $this->assertSame(1, $notes());
    }

    /**
     * «Чьи реквизиты отправить» (12.12.2026, владелец): выбор ставит схему железно — покупатель → «Напрямую» без снятия НДС, Р.О.С. →
     * Р.О.С. с НДС рукой; потом «без НДС» от поставщика схему не двигает. Окно письма — тем адресом, что открыла бы кнопка.
     */
    public function test_requisites_choice_fixes_scheme(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $deal = $deal->fresh();
        $this->assertTrue(\App\Offers\Actions\ChooseRequisites::offers($deal));
        $crm = fn (string $p) => \App\Support\Surface::Crm->url($p);

        // Покупателя ещё нет — вариант «покупатель» не выбрать.
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/requisites'), ['who' => 'buyer'])->assertSessionHasErrors('requisites');

        // Окно письма — очередью человека (`LetterPrompt`, 16.12.2026), не меткой сессии: её съедали соседние запросы, а `?window=` страницы перебивал.
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/requisites'), ['who' => 'ros', 'letters' => '/work/mail/new?offer=1&template=2'])
            ->assertRedirect();
        $this->assertSame(['/work/mail/new?offer=1&template=2'], \Illuminate\Support\Facades\Cache::get('letter-prompt:'.$this->admin->id));
        $deal = $deal->fresh();
        $this->assertSame(DealScheme::Ros, $deal->schemeOf());
        $this->assertNotNull($deal->scheme_fixed_at);
        $this->assertSame('human', $deal->offer->supplier_vat_source);
        $this->assertGreaterThan(0, (int) $deal->offer->supplier_vat);

        // Железно: «без НДС» в письме и счёт поставщика схему больше не двигают.
        \App\Offers\SupplierVat::put($deal->offer->fresh(), 0, 'letter', null, now()->addMinute(), \App\Billing\Robot::user());
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf());
        $this->assertGreaterThan(0, (int) $deal->offer->fresh()->supplier_vat);
    }

    public function test_our_company_is_not_a_buyer(): void
    {
        $inn = (string) Seller::Ros->config()['inn'];
        $rules = PartyRules::passport('buyer');
        $v = Validator::make(['buyer' => ['kind' => 'company', 'org' => 'ООО «Р.О.С.»', 'inn' => $inn, 'legal_address' => 'Москва', 'director' => 'Кузнецов']], $rules);
        $this->assertTrue($v->fails());
        $this->assertStringContainsString('не покупатель', $v->errors()->first('buyer.inn'));

        // Вписанный раньше «покупатель» Р.О.С. снимается переводом сделки через Р.О.С.
        $deal = $this->deal();
        $ros = User::create(['name' => 'ООО «Р.О.С.»', 'roles' => [Role::Buyer], 'manager_id' => $deal->buyer_id, 'approved_at' => now(), 'access' => []]);
        $party = Party::forUser($ros);
        $party->forceFill(['kind' => PartyKind::Company, 'inn' => $inn])->save();
        DealContract::for($deal)->forceFill(['buyer_user_id' => $ros->id, 'payer' => 'buyer'])->save();

        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $this->assertSame(DealScheme::Ros, $deal->fresh()->schemeOf());
        $this->assertNull(DealContract::for($deal->fresh())->buyer_user_id);
    }

    /**
     * Р.О.С. по умолчанию — счёт и договор на закупочную, подбор ссылкой (24.11.2026); сколько на счёт — вписывается (25.11.2026, владелец
     * по 7806/046/03674/26: «Р.О.С. 1 700 000, подбор ссылкой 160 000»), ссылка — остаток.
     */
    public function test_ros_selection_apart_by_default_and_car_price_by_hand(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $deal = $deal->fresh();
        $deal->forceFill(['commission' => 50000])->save();
        DealContract::for($deal);
        $deal = $deal->fresh();
        $this->assertTrue($deal->splitsSelection());
        $this->assertTrue($deal->canSplitSelection());
        // По умолчанию — закупочная вверх до 50 000 (`Deal::rosCar`, 11.12.2026: 932 000 — 950 000), остальное ссылкой.
        $this->assertSame(950000, Deal::rosCar(932000, 1600000));
        $this->assertSame(950000, Deal::rosCar(950000, 1600000));
        $this->assertSame(940000, Deal::rosCar(932000, 940000));
        $default = Deal::rosCar((int) $deal->cost, 1150000 - 50000);
        $this->assertSame($default, DealContract::priceFor($deal));
        $this->assertSame(1150000 - 50000 - $default, $deal->selectionDue());

        // Сверх закупочной в счёт — ссылка меньше на столько же; больше цены минус вознаграждение и меньше закупочной — нельзя.
        $car = (int) $deal->cost + 20000;
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $this->admin, 50000, carPrice: $car, setCarPrice: true);
        $deal = $deal->fresh();
        $this->assertSame($car, $deal->contract->car_price);
        $this->assertSame($car, DealContract::priceFor($deal));
        $this->assertSame($car, $deal->contract->price);
        $this->assertSame(1150000 - 50000 - $car, $deal->selectionDue());
        foreach ([(int) $deal->cost - 1, 1150000 - 50000 + 1] as $bad) {
            try {
                app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $this->admin, 50000, carPrice: $bad, setCarPrice: true);
                $this->fail('счёт '.$bad.' прошёл');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('car_price', $e->errors());
            }
        }
        // Вознаграждение выросло больше ссылки — счёт ужимается, ссылка не уходит в минус.
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal->fresh(), $this->admin, 1150000 - $car + 5000);
        $deal = $deal->fresh();
        $this->assertSame(0, $deal->linkDue());
        $this->assertSame(max((int) $deal->cost, $car - 5000), $deal->carPrice());
        // Снова умолчание — хранится пустым; закупочная ровно — вписанная.
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $this->admin, 50000, carPrice: $default, setCarPrice: true);
        $this->assertNull($deal->fresh()->contract->car_price);

        app(ChangeDealScheme::class)($deal, DealScheme::Prime, $this->admin);
        $prime = $deal->fresh();
        $this->assertFalse($prime->splitsSelection(), 'ПРАЙМ по умолчанию — в счёте за ТС');
        $this->assertTrue($prime->canSplitSelection());
    }

    /**
     * Счёт за подбор есть и не отправлен, а счёт за ТС не вышел: у покупателя-ИП нет адреса (29.12.2026, Tenet BKS-26-997035). Строка
     * счёта и ошибка называют, чего не хватает; вписали адрес — счёт есть.
     */
    public function test_ros_names_missing_buyer_address(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal, DealScheme::Ros, $this->admin);
        \App\Billing\Party::seller(\App\Billing\Seller::Ros)->forceFill(['inn' => '9704056013', 'bik' => '044525593', 'account' => '40702810701810001836', 'bank_name' => 'Банк', 'corr_account' => '30101810200000000593'])->save();
        $deal = $deal->fresh();
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $this->admin, 50000);
        // Прежний покупатель с данными — оба счёта стоят; сменили на ИП без адреса — счёт за ТС гаснет, подбор остаётся.
        $buyer = fn (string $phone, array $data) => app(\App\Offers\Actions\SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => $phone], 'buyer' => $data], $this->admin);
        $buyer('+7 900 555-44-32', ['kind' => 'ip', 'name' => 'Поляков Юрий Александрович', 'inn' => '771234567890', 'ogrn' => '319619600017815', 'legal_address' => 'г. Москва']);
        $this->assertTrue($deal->fresh()->hasSaleInvoice());
        $buyer('+7 900 555-44-33', ['kind' => 'ip', 'name' => 'Журавлев Александр Иванович', 'inn' => '616600347826', 'ogrn' => '319619600017814']);
        $deal = $deal->fresh();
        $this->assertFalse($deal->hasSaleInvoice());
        $this->assertTrue($deal->hasManagerInvoice(sent: false), 'счёт за подбор есть');
        $this->assertSame(['legal_address' => 'Адрес'], $deal->invoiceBlockers());
        $this->actingAs($this->admin);
        $this->assertStringContainsString('не указано: адрес', \Illuminate\Support\Facades\Blade::render('<x-deal.invoice-gaps :deal="$deal"/>', ['deal' => $deal, 'errors' => new \Illuminate\Support\ViewErrorBag]));
        $this->post('http://'.config('xcar.hosts.crm', 'crm.xcar.localhost').'/work/deals/'.$deal->id.'/invoices/sync')
            ->assertSessionHasErrors(['invoice' => 'Счёт не сформирован, не указано: адрес']);
        $deal->contract->buyer->party->forceFill(['legal_address' => 'г. Ростов-на-Дону'])->save();
        app(\App\Offers\Actions\SyncDealInvoices::class)($deal->fresh(), $this->admin);
        $this->assertTrue($deal->fresh()->hasSaleInvoice());
    }

    /**
     * Счёт Р.О.С. шкалой «в счёт | ссылкой» прямо в шторке «Принять» (18.12.2026, Мирошников: «1360 закупочная, 1400 счёт Р.О.С., 100 по
     * ссылке — как заполнить?»): вписанный — в договор, равный умолчанию — пустым, вне предела — ошибка, как в окне денег.
     */
    public function test_accept_sets_ros_car_price(): void
    {
        $deal = $this->deal(true);
        $offer = $deal->offer;
        $manager = $deal->buyer;
        // «Отдать» тому же менеджеру снова (подтверждение заводит `Give`): каждый раз новая сделка.
        $give = fn (?int $car) => app(\App\Offers\Actions\Give::class)(new \App\Offers\Giving($offer->fresh(), $manager, false, 1150000,
            scheme: DealScheme::Ros, commission: 50000, carPrice: $car), $this->admin)->fresh();

        $now = $give(1000000);
        $this->assertSame(DealScheme::Ros, $now->scheme);
        $this->assertSame(1000000, $now->contract->car_price);
        $this->assertSame(100000, $now->linkDue());

        // Умолчание (закупочная 900 000 вверх до 50 000 — она же) — пустым; не трогали — тоже.
        $this->assertNull($give(900000)->contract?->car_price);
        $this->assertNull($give(null)->contract?->car_price);

        foreach ([899999, 1100001] as $bad) {
            try {
                $give($bad);
                $this->fail('счёт '.$bad.' прошёл');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('car_price', $e->errors());
            }
        }
    }

    /**
     * Письмо с реквизитами при Р.О.С. — реквизиты нашего юрлица (25.11.2026, Sitrak C7H 7806/046/03674/26): подтверждение переприняли
     * другим менеджером — новой сделке письмо прежней засчитывается; при «страховой напрямую» (реквизиты покупателя) — нет.
     */
    public function test_requisites_letter_survives_reaccept_when_we_pay_supplier(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $deal->fresh()->forceFill(['created_at' => now()->subHour()])->save();
        $offer = $deal->offer->fresh();
        $stage = Stage::where('workflow_id', $offer->vendor->workflow(Track::Sale)->id)->where('name', 'Письмо с реквизитами')->firstOrFail();
        $this->assertTrue($stage->isRequisitesStep());
        $account = \Illuminate\Support\Facades\DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => '5491/046/00861/26', 'offer_id' => $offer->id]);
        $letter = \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'subject' => 'Реквизиты для счёта', 'text_body' => 'Реквизиты Р.О.С.', 'date_at' => now()->subMinutes(10), 'sent_at' => now()->subMinutes(10)]);
        $offer->log(\App\Offers\OfferEventType::SupplierLetter, $this->admin, ['letter' => $letter->id, 'template_id' => $stage->template_id]);
        // Альфа ответила на него счётом — письмо всё равно засчитывается, шаг встаёт на «поставщик ответил».
        $reply = \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'a@alfastrah.ru',
            'subject' => 'Re: Реквизиты для счёта', 'text_body' => 'Счёт во вложении', 'date_at' => now()->subMinutes(5)]);
        $offer->log(\App\Offers\OfferEventType::InsurerReplied, null, ['letter' => $reply->id, 'files' => true]);

        // Переприняли: прежняя сделка отменена, новая — через Р.О.С. же.
        $deal->fresh()->forceFill(['cancelled_at' => now(), 'closed_at' => now()])->save();
        $new = Deal::create(['offer_id' => $offer->id, 'buyer_id' => $deal->buyer_id, 'amount' => 1150000, 'cost' => $deal->cost, 'scheme' => DealScheme::Ros]);
        $offer->forceFill(['deal_id' => $new->id])->save();
        $this->assertTrue($new->created_at->gt($letter->sent_at));
        $this->assertSame($letter->id, \App\Offers\Listeners\MarkSupplierLetter::already($offer->fresh(), $stage)?->id);
        $position = $offer->fresh()->position(Track::Sale);
        $position->update(['stage_id' => $stage->id, 'waits_for' => \App\Workflow\WaitsFor::Us, 'payload' => null]);
        \App\Offers\Listeners\MarkSupplierLetter::credit($position->fresh(), $offer->fresh(), $letter);
        $this->assertSame('replied', $position->fresh()->letterStatus());

        // «Страховой напрямую» — в письме реквизиты прежнего покупателя: новой сделке не годится.
        $new->update(['scheme' => DealScheme::Insurer]);
        $this->assertNull(\App\Offers\Listeners\MarkSupplierLetter::already($offer->fresh(), $stage));
    }

    /**
     * Петля («Поставщик предложил другое время», «Оплата не поступила»): шаг с письмом уже прошли вперёд — вернулись, нужно новое
     * письмо; откат «Отменить шаг» — старое засчитывается. Переприём на том же шаге: ждущий разбор ответа поставщика и отметки оплаты
     * поставщику переходят к новой сделке (25.11.2026).
     */
    public function test_letter_loop_needs_new_letter_and_handover_keeps_supplier_facts(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $deal->fresh()->forceFill(['created_at' => now()->subHour()])->save();
        $offer = $deal->offer->fresh();
        $stage = Stage::where('workflow_id', $offer->vendor->workflow(Track::Sale)->id)->where('name', 'Письмо с реквизитами')->firstOrFail();
        $next = $stage->exits()->with('to')->get()->firstWhere('to_id', '!=', null)?->to ?? $stage;
        $account = \Illuminate\Support\Facades\DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => '5491/046/00861/26', 'offer_id' => $offer->id]);
        $letter = \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'subject' => 'Реквизиты для счёта', 'text_body' => 'Реквизиты Р.О.С.', 'date_at' => now()->subMinutes(10), 'sent_at' => now()->subMinutes(10)]);
        $offer->log(\App\Offers\OfferEventType::SupplierLetter, $this->admin, ['letter' => $letter->id, 'template_id' => $stage->template_id]);
        $this->assertSame($letter->id, \App\Offers\Listeners\MarkSupplierLetter::already($offer->fresh(), $stage)?->id);

        // Шаг прошли вперёд выходом — петлёй назад письмо не засчитывается, откатом — засчитывается.
        $offer->log(\App\Offers\OfferEventType::StageEntered, $this->admin, ['from_id' => $stage->id, 'to_id' => $next->id === $stage->id ? 0 : $next->id, 'exit' => 'Счёт от поставщика получен', 'track' => 'sale']);
        $this->assertNull(\App\Offers\Listeners\MarkSupplierLetter::already($offer->fresh(), $stage));
        $this->assertSame($letter->id, \App\Offers\Listeners\MarkSupplierLetter::already($offer->fresh(), $stage, undo: true)?->id);

        // Переприём: разбор ответа поставщика и оплата поставщику — новой сделке.
        $previous = $deal->fresh();
        $previous->forceFill(['prepaid_at' => now()->subDay(), 'supplier_paid_at' => now()->subDay()])->save();
        $reply = \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'a@alfastrah.ru',
            'subject' => 'Re: Реквизиты', 'text_body' => 'Счёт', 'date_at' => now()->subMinutes(5)]);
        $review = \App\Offers\ReplyReview::create(['deal_id' => $previous->id, 'offer_id' => $offer->id, 'message_id' => $reply->id, 'state' => \App\Offers\ReplyReview::PENDING]);
        $previous->forceFill(['cancelled_at' => now(), 'closed_at' => now()])->save();
        $new = Deal::create(['offer_id' => $offer->id, 'buyer_id' => $previous->buyer_id, 'amount' => 1150000, 'cost' => $previous->cost, 'scheme' => DealScheme::Ros]);
        $offer->forceFill(['deal_id' => $new->id])->save();
        app(\App\Offers\Actions\CarryDeal::class)($previous->fresh(), $new);
        app(\App\Offers\Actions\Give::class)->handOver($offer->fresh(), $previous, $new, $this->admin);
        $this->assertSame($new->id, $review->fresh()->deal_id);
        $this->assertNotNull($new->fresh()->prepaid_at);
        $this->assertNotNull($new->fresh()->supplier_paid_at);
    }

    /**
     * Ответ шагу — только в ветке письма и только не разобранный («Ответ не нужен»); «сообщили не письмом» находится и после отката;
     * оплата поставщику переходит к новой сделке, только когда платило наше юрлицо (25.11.2026, ревью).
     */
    public function test_reply_thread_handled_reply_by_hand_and_pay_flags(): void
    {
        $deal = $this->deal(true);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Ros, $this->admin);
        $deal->fresh()->forceFill(['created_at' => now()->subHour()])->save();
        $offer = $deal->offer->fresh();
        $stage = Stage::where('workflow_id', $offer->vendor->workflow(Track::Sale)->id)->where('name', 'Письмо с реквизитами')->firstOrFail();
        $account = \Illuminate\Support\Facades\DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => '5491/046/00861/26', 'offer_id' => $offer->id]);
        $other = \App\Mail\Thread::create(['account_id' => $account, 'subject' => 'Вывоз', 'offer_id' => $offer->id]);
        $msg = fn ($t, string $dir, int $minutes) => \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $t->id, 'direction' => $dir,
            'from_email' => $dir === 'out' ? 'deal@xcar.ru' : 'a@alfastrah.ru', 'subject' => 'x', 'text_body' => 'x', 'date_at' => now()->subMinutes($minutes),
            'sent_at' => $dir === 'out' ? now()->subMinutes($minutes) : null]);
        $letter = $msg($thread, 'out', 30);
        $at = $letter->sent_at;
        // Телефон для вывоза в другой ветке — шагу не ответ.
        $phone = $msg($other, 'in', 20);
        $offer->log(\App\Offers\OfferEventType::InsurerReplied, null, ['letter' => $phone->id, 'contact' => true]);
        $this->assertNull(\App\Offers\Listeners\MarkSupplierLetter::replyAfter($offer, $at, $thread->id));
        // Ответ в ветке, потом «Ответ не нужен» — не воскресает.
        $reply = $msg($thread, 'in', 15);
        $offer->log(\App\Offers\OfferEventType::InsurerReplied, null, ['letter' => $reply->id]);
        $this->assertSame($reply->id, \App\Offers\Listeners\MarkSupplierLetter::replyAfter($offer, $at, $thread->id)?->id);
        $this->travel(1)->minutes();
        $position = $offer->fresh()->position(Track::Sale);
        $position->update(['stage_id' => $stage->id, 'waits_for' => \App\Workflow\WaitsFor::Us,
            'payload' => ['letter_id' => $letter->id, 'letter_at' => $at->toIso8601String(), 'reply_at' => $reply->date_at->toIso8601String()]]);
        $this->assertTrue($position->fresh()->setRelation('offer', $offer)->replyHandled());
        $this->assertNull(\App\Offers\Listeners\MarkSupplierLetter::replyAfter($offer, $at, $thread->id));

        // «Сообщили не письмом» — отметкой с шаблоном; после отката находится.
        $position->fresh()->update(['payload' => null, 'waits_for' => \App\Workflow\WaitsFor::Us]);
        $this->travel(1)->minutes();
        app(\App\Workflow\Actions\SkipLetter::class)($offer->fresh(), $this->admin);
        $this->assertNotNull(\App\Offers\Listeners\MarkSupplierLetter::byHand($offer->fresh(), $stage, undo: true));

        // «Страховой напрямую»: оплату поставщику делал прежний покупатель — новой сделке не переносится.
        $previous = $deal->fresh();
        $previous->forceFill(['scheme' => DealScheme::Insurer, 'prepaid_at' => now(), 'supplier_paid_at' => now(), 'cancelled_at' => now(), 'closed_at' => now()])->save();
        $new = Deal::create(['offer_id' => $offer->id, 'buyer_id' => $previous->buyer_id, 'amount' => 1150000, 'cost' => $previous->cost, 'scheme' => DealScheme::Insurer]);
        $offer->forceFill(['deal_id' => $new->id])->save();
        app(\App\Offers\Actions\CarryDeal::class)($previous->fresh(), $new);
        app(\App\Offers\Actions\Give::class)->handOver($offer->fresh(), $previous, $new, $this->admin);
        $this->assertNull($new->fresh()->prepaid_at);
        $this->assertNull($new->fresh()->supplier_paid_at);
    }
}
