<?php

namespace Tests\Feature;

use App\Billing\ActForm;
use App\Billing\Actions\FixClosingDocument;
use App\Billing\Actions\TickInvoices;
use App\Billing\Actions\VoidInvoice;
use App\Billing\Acts\RegistryAct;
use App\Billing\Cadence;
use App\Billing\Charge;
use App\Billing\ChargeKind;
use App\Billing\Closing;
use App\Billing\ClosingDoc;
use App\Billing\ClosingText;
use App\Billing\DocNumbers;
use App\Billing\Invoice;
use App\Billing\InvoiceState;
use App\Billing\Numbering;
use App\Billing\Party;
use App\Billing\Seller;
use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
use App\Support\Money;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Tariff;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Закрытие месяца по прежним документам (архив «СТОЯНКА», 05.11.2026): номер «ГГГГММДД-NN», ИП без НДС, эвакуация
 * своим счётом, акт — файлом формы страховой. Ошибка здесь — двойной номер, НДС в счёте ИП или эвакуация в счёте
 * хранения по чужому договору.
 */
class ParkClosingDocsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vendor $vendor;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('media-library.disk_name'));
        Storage::fake('private');
        Notification::fake();
        Carbon::setTestNow('2026-11-05 12:00');
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin, Role::ParkAdmin], 'approved_at' => now()]);
        $party = Party::create(['kind' => 'company', 'name' => 'АО «СОГАЗ»', 'inn' => '7736035485', 'kpp' => '997950001', 'legal_address' => '107078, г. Москва']);
        $this->vendor = Vendor::create(['name' => 'СОГАЗ тест', 'party_id' => $party->id, 'billing_cadence' => Cadence::Monthly, 'act_form' => ActForm::Sogaz,
            'agreement_number' => 'СОХ/2/23/3350', 'agreement_date' => '2023-08-24', 'tow_agreement_number' => 'Э/2/23/3351', 'tow_agreement_date' => '2023-07-28']);
        Tariff::create(['vendor_id' => $this->vendor->id, 'category' => 'passenger', 'service' => 'storage', 'from_day' => 1, 'price' => 100, 'valid_from' => '2023-01-01']);
        $yard = Yard::create(['name' => 'Дорофеева', 'is_active' => true, 'settlement_id' => City::main()]);
        $this->vehicle = Vehicle::create(['vendor_id' => $this->vendor->id, 'yard_id' => $yard->id, 'state' => VehicleState::Stored, 'accepted_at' => '2026-10-01 10:00',
            'vin' => 'XW8ZZZ61ZHG035220', 'ref' => 'SGZA0000933697D№0000001', 'category' => 'passenger']);
    }

    /**
     * Единая база номеров (10.12.2026, владелец: «единая база номеров-счетов для счетов, актов и договоров с железной очередью»):
     * один номер на всё, места страховых 1-го числа первыми, прочее после последнего места, новая страховая — в конец.
     * Ошибка здесь — два документа одним номером.
     */
    public function test_doc_numbers_one_queue_with_insurer_slots(): void
    {
        $day = Carbon::parse('2026-12-07');
        $this->assertSame('20261207-01', DocNumbers::take($day, 'invoice', ['seller' => 'park']));
        $this->assertSame('20261207-02', DocNumbers::take($day, 'deal', ['seller' => 'ros']));   // продавец не делит очередь
        // Выданный раньше номер (договор старой очереди) — занят: следующий.
        \DB::table('doc_numbers')->insert(['code' => '20261207-03', 'day' => '2026-12-07', 'n' => 3, 'kind' => 'deal', 'created_at' => now()]);
        $this->assertSame('20261207-04', DocNumbers::take($day, 'invoice'));

        // 1-е число: места страховых первыми, счёт за тачку — после последнего места, место без хранения пропускается.
        foreach (['p1:park', 'p2:prime', 'p3:park'] as $group) {
            DocNumbers::slot($group, true);
        }
        $first = Carbon::parse('2027-01-01');
        $this->assertSame('20270101-01', DocNumbers::take($first, 'month', [], DocNumbers::slot('p1:park')));
        $this->assertSame('20270101-04', DocNumbers::take($first, 'deal'));                         // после места 3
        $this->assertSame('20270101-03', DocNumbers::take($first, 'month', [], DocNumbers::slot('p3:park')));
        // Новая страховая после счёта за тачку: место 4 уже занято счётом — в этот раз последней, место остаётся её.
        $this->assertSame(4, DocNumbers::slot('p9:park', true));
        $this->assertSame('20270101-05', DocNumbers::take($first, 'month', [], 4));
        $this->assertSame('20270201-04', DocNumbers::take(Carbon::parse('2027-02-01'), 'month', [], 4));
        $this->assertSame('20270201-05', DocNumbers::take(Carbon::parse('2027-02-01'), 'invoice'));
        // Свой номер из архива — занят второй раз нельзя.
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        DocNumbers::claim('20270101-01', 'month');
    }

    /**
     * Номер и дата документа месяца — 1-е число следующего (10.12.2026, владелец: «отчет-акт за ноябрь и счет за ноябрь оба
     * 1 декабря»): сверка закрепляет номер за документом, второй документ того дня — следующим, повтор — тот же, счёт — им же.
     * Ошибка здесь — счёт со ссылкой на акт, номера которого страховая не видела.
     */
    public function test_review_reserves_first_of_next_month(): void
    {
        Charge::create(['party_id' => $this->vendor->party_id, 'vehicle_id' => $this->vehicle->id, 'kind' => ChargeKind::Tow, 'title' => 'Подача эвакуатора',
            'qty' => 1, 'unit' => 'pc', 'price' => 16000, 'amount' => 16000, 'period_from' => '2026-10-01', 'created_by' => $this->admin->id]);
        $month = Carbon::parse('2026-10-01');
        $groups = Closing::items($month)->groupBy(fn ($i) => Closing::groupOf($i))->keys();
        [$storageGroup, $towGroup] = str_starts_with($groups[0], 'tow:') ? [$groups[1], $groups[0]] : [$groups[0], $groups[1]];

        Carbon::setTestNow('2026-11-09 12:00');
        $tow = ClosingText::reserve($month, $towGroup, Seller::Park);
        $this->assertSame('20261101-01', $tow->code);
        $this->assertSame(1, DocNumbers::slot($towGroup));                                  // место группы — с первым номером
        $this->assertSame('20261101-02', Closing::draft($month, $storageGroup)->code);
        $this->assertSame('2026-11-01', Closing::draft($month, $storageGroup)->issued_at->toDateString());
        $this->assertSame('20261101-01', ClosingText::reserve($month, $towGroup, Seller::Park)->code);

        Carbon::setTestNow('2026-11-17 12:00');
        $this->assertSame('2026-11-17', ClosingText::day(Carbon::parse('2026-11-01'))->toDateString());   // месяц не кончился — не из будущего
        $vars = (new \ReflectionMethod(RegistryAct::class, 'vars'))->invoke(app(RegistryAct::class), Closing::draft($month, $towGroup), true);
        $this->assertSame(['20261101-01', '01.11.2026'], [$vars['number'], $vars['date']]);
        $storage = app(FixClosingDocument::class)($month, $storageGroup, $this->admin);
        $sent = app(FixClosingDocument::class)($month, $towGroup, $this->admin);
        $this->assertSame(['20261101-02', '2026-11-01'], [$storage->code, $storage->issued_at->toDateString()]);
        $this->assertSame(['20261101-01', '2026-11-01', '20261101-01'], [$sent->code, $sent->issued_at->toDateString(), $sent->actNo()]);
        $this->assertStringContainsString('20261101-01', $sent->getFirstMedia('act')->file_name);
    }

    public function test_draft_is_live_and_fix_records_it(): void
    {
        Charge::create(['party_id' => $this->vendor->party_id, 'vehicle_id' => $this->vehicle->id, 'kind' => ChargeKind::Tow, 'title' => 'Подача эвакуатора',
            'qty' => 1, 'unit' => 'pc', 'price' => 16000, 'amount' => 16000, 'period_from' => '2026-10-01', 'created_by' => $this->admin->id]);
        $month = Carbon::parse('2026-10-01');
        $groups = Closing::items($month)->groupBy(fn ($i) => Closing::groupOf($i))->keys();
        $this->assertCount(2, $groups);
        [$storageGroup, $towGroup] = str_starts_with($groups[0], 'tow:') ? [$groups[1], $groups[0]] : [$groups[0], $groups[1]];

        // Живой: ничего не записано, сумма по текущим данным, номер — какой получит: 1-го числа следующего месяца.
        $draft = Closing::draft($month, $storageGroup);
        $this->assertFalse($draft->exists);
        $this->assertSame(3100.0, (float) $draft->total);             // 31 сутки по 100, без эвакуации
        $this->assertSame('20261101-01', $draft->code);
        $this->assertSame('2026-11-01', $draft->issued_at->toDateString());
        $this->assertSame(0, Invoice::count());
        $this->assertNull($this->vehicle->fresh()->storage_billed_until);

        $storage = app(FixClosingDocument::class)($month, $storageGroup, $this->admin);
        $tow = app(FixClosingDocument::class)($month, $towGroup, $this->admin);
        $this->assertSame(3100.0, (float) $storage->total);
        $this->assertSame(16000.0, (float) $tow->total);
        $this->assertNull($storage->vat_rate);                         // ИП — без НДС
        $this->assertNotNull($storage->sent_at);
        $this->assertSame('№ 20261101-01', $storage->label());
        $this->assertSame('2026-11-01', $storage->issued_at->toDateString());
        $this->assertTrue($storage->due_at->gt(now()));                // срок — от дня отправки
        $this->assertSame('20261101-02', $tow->code);
        $this->assertSame(0, ClosingText::count());
        $this->assertStringEndsWith('.xlsx', $storage->getFirstMedia('act')->file_name);
        $this->assertStringContainsString('Акт по эвакуации', $tow->getFirstMedia('act')->file_name);
        $this->assertSame('2026-10-31', $this->vehicle->fresh()->storage_billed_until->toDateString());
        $this->assertNull(Closing::draft($month, $storageGroup));       // отправлен — живого больше нет
        $this->assertNull(Closing::drift($storage));
    }

    /** Данные отправленного исправили — «изменилось», исправленный уходит тем же номером и «ред. 1», прежний аннулирован. */
    public function test_changed_after_sending_is_revised_with_same_number(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $sent = app(FixClosingDocument::class)($month, $group, $this->admin);
        $this->vehicle->fresh()->update(['accepted_at' => '2026-10-05 10:00']);

        $this->assertSame(['was' => 3100.0, 'now' => 2700.0], Closing::drift($sent->fresh()));
        $revised = app(FixClosingDocument::class)($month, $group, $this->admin, $sent->fresh());
        $this->assertSame(InvoiceState::Void, $sent->fresh()->state);
        $this->assertSame($sent->code, $revised->code);
        $this->assertSame(1, $revised->revision);
        $this->assertSame(2700.0, (float) $revised->total);
        $this->assertSame('№ 20261101-01, ред. 1', $revised->label());
        $this->assertSame('2026-11-01', $revised->issued_at->toDateString());
        $this->assertNull(Closing::drift($revised));
    }

    /**
     * Даты ТС поправили после отправки (30.11.2026, владелец по Kia Совкомбанка: «надо, чтобы пересчитывалась сразу», «и счёт
     * тоже»): отправленный реестр её месяца исправляется сам — тот же номер, следующая редакция, страховой ещё не ушёл
     * («отправить исправленный»); «Отправили сами» отмечает эту же редакцию, новой не заводит. Оплаченный не трогается.
     */
    public function test_dates_change_revises_sent_registry_at_once(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $sent = app(FixClosingDocument::class)($month, $group, $this->admin);

        $this->actingAs($this->admin)->from(Surface::Park->url('/cars/'.$this->vehicle->id))
            ->post(Surface::Park->url('/cars/'.$this->vehicle->id.'/dates'), ['accepted_at' => '2026-10-05'])
            ->assertSessionHas('toast', fn ($t) => str_contains($t, 'исправлен: '.Money::rub(3100).' → '.Money::rub(2700)));
        $this->assertSame(InvoiceState::Void, $sent->fresh()->state);
        $revised = Invoice::where('state', InvoiceState::Issued)->sole();
        $this->assertSame([$sent->code, 1, 2700.0], [$revised->code, $revised->revision, (float) $revised->total]);
        $this->assertNull($revised->sent_at);
        $doc = ClosingDoc::find('i'.$revised->id);
        $this->assertSame('resend', $doc->state);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/i'.$revised->id))->assertOk()
            ->assertSee('Отправить исправленный')->assertSee('стало');

        // Ушёл сам — та же редакция, новой нет.
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/draft/fix'), ['month' => '2026-10', 'group' => $group, 'replaces' => $revised->id, 'sent_on' => '2026-11-05'])
            ->assertRedirect('/money/closing/i'.$revised->id);
        $this->assertNotNull($revised->fresh()->sent_at);
        $this->assertSame(2, Invoice::count());
        $this->assertSame('due', ClosingDoc::find('i'.$revised->id)->state);

        // Оплаченный (и частично) — сам не исправляется: «Изменилось после отправки».
        $revised->update(['paid' => 1000]);
        $this->actingAs($this->admin)->post(Surface::Park->url('/cars/'.$this->vehicle->id.'/dates'), ['accepted_at' => '2026-10-07']);
        $this->assertSame(2, Invoice::count());
        $this->assertNotNull(Closing::drift($revised->fresh()));
    }

    /**
     * Сентябрь и октябрь отправлены, сентябрь исправили: октябрь остаётся выставленным, второй раз не всплывает.
     */
    public function test_revising_earlier_month_keeps_later_billed(): void
    {
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        $sep = Carbon::parse('2026-09-01');
        $oct = Carbon::parse('2026-10-01');
        $group = Closing::items($sep)->map(fn ($i) => Closing::groupOf($i))->first();
        $september = app(FixClosingDocument::class)($sep, $group, $this->admin);
        $october = app(FixClosingDocument::class)($oct, $group, $this->admin);
        $this->assertSame('2026-10-31', $this->vehicle->fresh()->storage_billed_until->toDateString());

        $this->vehicle->fresh()->update(['accepted_at' => '2026-09-03 10:00']);
        $this->assertSame(['was' => 3000.0, 'now' => 2800.0], Closing::drift($september->fresh()));
        $revised = app(FixClosingDocument::class)($sep, $group, $this->admin, $september->fresh());
        $this->assertSame(2800.0, (float) $revised->total);
        $this->assertSame('2026-10-31', $this->vehicle->fresh()->storage_billed_until->toDateString());
        $this->assertNull(Closing::draft($oct, $group));             // октябрь не всплыл живым
        $this->assertSame(InvoiceState::Issued, $october->fresh()->state);
    }

    /**
     * Сутки хранения (`StorageDays`, 30.11.2026): пересборка (правка даты, ставки) не снимает выставленное; прайс, заведённый
     * задним числом, даёт невыставленные суммы, а не «вне системы»; нулевые сутки не двигают «выставлено по»; «выставлено по»,
     * вписанное руками, — сутки до него выставлены вне системы.
     */
    public function test_storage_days_keep_billing_through_rebuilds(): void
    {
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        $sep = Carbon::parse('2026-09-01');
        $group = Closing::items($sep)->map(fn ($i) => Closing::groupOf($i))->first();
        $september = app(FixClosingDocument::class)($sep, $group, $this->admin);
        $this->vehicle->fresh()->update(['storage_rate' => 150]);
        $this->assertSame(30, \Illuminate\Support\Facades\DB::table('park_storage_days')->whereIn('charge_id', $september->charges()->pluck('id'))->count());
        $this->assertSame(['was' => 3000.0, 'now' => 4500.0], Closing::drift($september->fresh()));
        $this->assertSame('2026-09-30', $this->vehicle->fresh()->storage_billed_until->toDateString());

        // Без прайса — нулевые сутки: дата не двигается; прайс завели — суммы не выставлены.
        $bare = Vehicle::create(['vendor_id' => $this->vendor->id, 'yard_id' => $this->vehicle->yard_id, 'state' => VehicleState::Stored, 'accepted_at' => '2026-10-10 10:00',
            'vin' => 'XW8ZZZ61ZHG035288', 'ref' => 'B-1', 'category' => 'truck']);
        $this->assertNull($bare->fresh()->storage_billed_until);
        Tariff::create(['vendor_id' => $this->vendor->id, 'category' => 'truck', 'service' => 'storage', 'from_day' => 1, 'price' => 200, 'valid_from' => '2023-01-01']);
        $this->assertSame(22, Closing::items(Carbon::parse('2026-10-01'))->firstWhere('vehicle.id', $bare->id)['days']);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('park_storage_days')->where('vehicle_id', $bare->id)->where('outside', true)->count());

        // Вписали «выставлено по» руками (выставлено вне системы) — сутки до него не всплывают.
        $bare->fresh()->update(['storage_billed_until' => '2026-10-31']);
        $this->assertNull(Closing::items(Carbon::parse('2026-10-01'))->firstWhere('vehicle.id', $bare->id));
        $this->assertSame('2026-10-31', $bare->fresh()->storage_billed_until->toDateString());
    }

    /**
     * Сентябрь аннулировали при живом октябре (30.11.2026, сутки `StorageDays`): снова живы ровно сутки сентября, октябрь
     * остаётся выставленным и не всплывает.
     */
    public function test_voiding_earlier_month_reopens_only_its_days(): void
    {
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        $sep = Carbon::parse('2026-09-01');
        $oct = Carbon::parse('2026-10-01');
        $group = Closing::items($sep)->map(fn ($i) => Closing::groupOf($i))->first();
        $september = app(FixClosingDocument::class)($sep, $group, $this->admin);
        app(FixClosingDocument::class)($oct, $group, $this->admin);

        app(VoidInvoice::class)($september->fresh(), $this->admin);
        $this->assertSame(30, Closing::items($sep)->firstWhere('vehicle.id', $this->vehicle->id)['days']);
        $this->assertNull(Closing::draft($oct, $group));
        $this->assertNull($this->vehicle->fresh()->storage_billed_until);
    }

    /**
     * ТС завели задним числом в отправленный месяц (30.11.2026, Kia Ceed СОГАЗа): отдельного документа нет, отправленный
     * «изменился», исправленный берёт её вместе с прежними.
     */
    public function test_late_car_goes_into_revised_sent_month(): void
    {
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        $sep = Carbon::parse('2026-09-01');
        $group = Closing::items($sep)->map(fn ($i) => Closing::groupOf($i))->first();
        $sent = app(FixClosingDocument::class)($sep, $group, $this->admin);
        $late = Vehicle::create(['vendor_id' => $this->vehicle->vendor_id, 'yard_id' => $this->vehicle->yard_id, 'state' => VehicleState::Released,
            'accepted_at' => '2026-09-10 10:00', 'released_at' => '2026-09-19 12:00', 'vin' => 'XW8ZZZ61ZHG035299', 'ref' => 'L-1', 'category' => 'passenger']);

        $this->assertNotNull(Closing::drift($sent->fresh()));
        $this->assertFalse(ClosingDoc::window()->flatten(1)->contains(fn ($d) => $d->invoice === null && $d->group === $group && $d->month->eq($sep)));
        $revised = app(FixClosingDocument::class)($sep, $group, $this->admin, $sent->fresh());
        $this->assertEqualsCanonicalizing([$this->vehicle->id, $late->id], $revised->charges()->pluck('vehicle_id')->unique()->values()->all());
        $this->assertSame('2026-09-19', $late->fresh()->storage_billed_until->toDateString());
    }

    /**
     * ТС убрали из документа месяца (17.12.2026, СОГАЗ Москва: «убрать временно из списка за ноябрь мерс CLA»): документ без неё,
     * её сутки ждут; вернули — отправленный «изменился» и уходит исправленным с ней. Ошибка здесь — машина пропала из денег навсегда.
     */
    public function test_held_car_leaves_month_and_comes_back_into_revision(): void
    {
        $oct = Carbon::parse('2026-10-01');
        $other = Vehicle::create(['vendor_id' => $this->vehicle->vendor_id, 'yard_id' => $this->vehicle->yard_id, 'state' => VehicleState::Stored,
            'accepted_at' => '2026-10-10 10:00', 'vin' => 'WDD1183441N000001', 'ref' => 'H-1', 'category' => 'passenger']);
        $group = Closing::items($oct)->map(fn ($i) => Closing::groupOf($i))->first();
        $this->assertSame(5300.0, (float) Closing::draft($oct, $group)->total);

        \App\Billing\ClosingHolds::put($other, $oct, $this->admin);
        $this->assertSame(3100.0, (float) Closing::draft($oct, $group)->total);
        $this->assertSame([$other->id], Closing::heldOf($oct, $group)->pluck('vehicle.id')->all());
        $key = ClosingDoc::window()->flatten(1)->first(fn ($d) => $d->group === $group && $d->month->eq($oct))->key;
        $this->actingAs($this->admin)->get(\App\Support\Surface::Park->url('/money/closing/'.$key))->assertOk()->assertSee('Убрана из документа')->assertSee('Вернуть')->assertSee('Убрать машину из документа');
        $sent = app(FixClosingDocument::class)($oct, $group, $this->admin);
        $this->assertSame([$this->vehicle->id], $sent->charges()->pluck('vehicle_id')->unique()->values()->all());
        $this->assertNull(Closing::drift($sent->fresh()));

        \App\Billing\ClosingHolds::drop($other, $oct);
        $this->assertSame(['was' => 3100.0, 'now' => 5300.0], Closing::drift($sent->fresh()));
        $revised = app(FixClosingDocument::class)($oct, $group, $this->admin, $sent->fresh());
        $this->assertSame($sent->code, $revised->code);
        $this->assertEqualsCanonicalizing([$this->vehicle->id, $other->id], $revised->charges()->pluck('vehicle_id')->unique()->values()->all());
    }

    /**
     * Октябрь отправили раньше сентября (30.11.2026): в октябре только октябрь, сентябрь остаётся живым со своими днями;
     * «выставлено по» без дыр — после сентября проходит и октябрь, второй раз ничего не всплывает.
     */
    public function test_later_month_sent_first_keeps_earlier_open(): void
    {
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        $sep = Carbon::parse('2026-09-01');
        $oct = Carbon::parse('2026-10-01');
        $group = Closing::items($oct)->map(fn ($i) => Closing::groupOf($i))->first();
        $october = app(FixClosingDocument::class)($oct, $group, $this->admin);
        $this->assertSame(31, (int) $october->charges()->sum('qty'));
        $this->assertNull($this->vehicle->fresh()->storage_billed_until);
        $this->assertSame(30, Closing::items($sep)->firstWhere('vehicle.id', $this->vehicle->id)['days']);
        $this->assertNull(Closing::items($oct)->firstWhere('vehicle.id', $this->vehicle->id));

        app(FixClosingDocument::class)($sep, $group, $this->admin);
        $this->assertSame('2026-10-31', $this->vehicle->fresh()->storage_billed_until->toDateString());
        $this->assertNull(Closing::draft($sep, $group));
        $this->assertNull(Closing::draft($oct, $group));
    }

    /**
     * Документ месяца — строго свой месяц (05.11.2026, владелец: «в счёте за октябрь строки, выданные в сентябре»): по выдаче —
     * выданные в нём; помесячно — свои дни месяца (с 30.11.2026); эвакуация — в месяц своей даты.
     */
    public function test_month_holds_only_its_own_cars(): void
    {
        $sep = Carbon::parse('2026-09-01');
        $oct = Carbon::parse('2026-10-01');
        $alfa = Vendor::create(['name' => 'Альфа тест', 'party_id' => $this->vendor->party_id, 'billing_cadence' => Cadence::Release, 'act_form' => ActForm::Report]);
        Tariff::create(['vendor_id' => $alfa->id, 'category' => 'passenger', 'service' => 'storage', 'from_day' => 1, 'price' => 300, 'valid_from' => '2023-01-01']);
        $yard = $this->vehicle->yard_id;
        $september = Vehicle::create(['vendor_id' => $alfa->id, 'yard_id' => $yard, 'state' => VehicleState::Released, 'accepted_at' => '2026-09-01 10:00', 'released_at' => '2026-09-17 12:00', 'vin' => 'XW8ZZZ61ZHG035221', 'ref' => 'A-1', 'category' => 'passenger']);
        $october = Vehicle::create(['vendor_id' => $alfa->id, 'yard_id' => $yard, 'state' => VehicleState::Released, 'accepted_at' => '2026-09-20 10:00', 'released_at' => '2026-10-10 12:00', 'vin' => 'XW8ZZZ61ZHG035222', 'ref' => 'A-2', 'category' => 'passenger']);
        $this->vehicle->update(['accepted_at' => '2026-09-01 10:00']);
        Charge::create(['party_id' => $this->vendor->party_id, 'vehicle_id' => $this->vehicle->id, 'kind' => ChargeKind::Tow, 'title' => 'Подача эвакуатора',
            'qty' => 1, 'unit' => 'pc', 'price' => 16000, 'amount' => 16000, 'period_from' => '2026-09-01', 'created_by' => $this->admin->id]);
        $cars = fn ($month, $tow = false) => Closing::items($month)->where('tow', $tow)->pluck('vehicle.id')->unique()->sort()->values()->all();

        // По выдаче: выданная 17.09 — только в сентябре, пока сентябрь не отправлен — тоже.
        $this->assertSame([$this->vehicle->id, $september->id], $cars($sep));
        // Октябрь: выданная 10.10 по выдаче и помесячная своими днями.
        $this->assertSame([$this->vehicle->id, $october->id], $cars($oct));
        // Помесячно — свои дни в каждом месяце (30.11.2026): сентябрь не отправлен, а октябрь уже со своими 31 сутками.
        $this->assertSame(30, Closing::items($sep)->firstWhere('vehicle.id', $this->vehicle->id)['days']);
        $this->assertSame(31, Closing::items($oct)->firstWhere('vehicle.id', $this->vehicle->id)['days']);
        // Эвакуация 01.09 — в сентябре, не в октябре.
        $this->assertSame([$this->vehicle->id], $cars($sep, true));
        $this->assertSame([], $cars($oct, true));

        $group = Closing::items($sep)->firstWhere('vehicle.id', $this->vehicle->id);
        app(FixClosingDocument::class)($sep, Closing::groupOf($group), $this->admin);
        // Сентябрь отправлен — помесячная в октябре, 31 сутки.
        $this->assertSame(31, Closing::items($oct)->firstWhere('vehicle.id', $this->vehicle->id)['days']);
    }

    /**
     * Экран «Счета и акты» — таблицей по месяцам, строка ведёт сразу на страницу документа (окошка нет; живой — по
     * ключу месяца и группы, старый `?peek=` — туда же); «Отправили сами» записывает, кто отметил, и ведёт на страницу
     * отправленного.
     */
    /**
     * «Текст счёта» (17.11.2026, владелец: счёт Альфе от 17.11, акт — № 20261109-01 от 09.11.2026): у черновика номер и дата
     * акта встают в строку счёта и в отчёт-акт, отправка переносит их в счёт; у записанного — правка пересобирает файл акта,
     * своя строка остаётся своей, а совпавшая с собранной своей не пишется.
     */
    /** «Текст счёта» — основание и строка; номер и дата акта всегда счёта (10.12.2026, владелец: «чтобы не было, что счёт -03, а акт -01»). */
    public function test_text_sheet_edits_line_and_act_follows_invoice(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $key = ClosingDoc::liveKey($month, $group);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/'.$key))->assertOk()->assertSee('Текст счёта')->assertDontSee('Номер акта');
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/closing/'.$key.'/text'), ['basis' => 'Договор № 1',
            'line_title' => Closing::draft($month, $group)->registryLine()])->assertRedirect();
        $this->assertSame(['basis' => 'Договор № 1', 'line_title' => null], ClosingText::sole()->only(['basis', 'line_title']));

        $draft = Closing::draft($month, $group);
        $this->assertStringEndsWith('согласно акту № 20261101-01 от 01.11.2026', $draft->registryLine());
        $vars = (new \ReflectionMethod(RegistryAct::class, 'vars'))->invoke(app(RegistryAct::class), $draft, false);
        $this->assertSame(['20261101-01', '01.11.2026'], [$vars['number'], $vars['date']]);

        // Строка с закреплённым номером не стирается, когда текст вернули к собранному.
        ClosingText::reserve($month, $group, Seller::Park);
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/closing/'.$key.'/text'), ['basis' => $draft->contractText() ?? '', 'line_title' => ''])->assertRedirect();
        $this->assertSame('20261101-01', ClosingText::sole()->code);

        $sent = app(FixClosingDocument::class)($month, $group, $this->admin);
        $this->assertSame(['20261101-01', '20261101-01'], [$sent->code, $sent->actNo()]);
        $this->assertSame(0, ClosingText::count());
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/closing/i'.$sent->id.'/text'), ['basis' => 'Договор № 1', 'line_title' => 'Хранение за октябрь'])->assertRedirect();
        $sent->refresh();
        $this->assertSame(['20261101-01', 'Договор № 1', 'Хранение за октябрь'], [$sent->actNo(), $sent->basisText(), $sent->registryLine()]);
        $this->assertCount(1, $sent->getMedia('act'));
    }

    public function test_screen_lists_months_and_opens_page(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $key = ClosingDoc::liveKey($month, $group);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing'))->assertOk()
            ->assertSee('Октябрь')->assertSee('СОГАЗ тест')->assertSee('href="/money/closing/'.$key.'"', false);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing?peek='.$key))->assertRedirect('/money/closing/'.$key);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/'.$key))->assertOk()
            ->assertSee('Отправить')->assertSee('Отправили сами')->assertDontSee('Не вошли')->assertSee('data-detail-key="'.$this->vehicle->id.'"', false);
        // Окошко ТС — тем же модулем, что в «Наличии»; чужая ТС окошка не открывает.
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/'.$key.'?peek='.$this->vehicle->id), ['Turbo-Frame' => 'detail'])
            ->assertOk()->assertSee($this->vehicle->titleWithYear());

        $this->actingAs($this->admin)->post(Surface::Park->url('/money/draft/fix'), ['month' => '2026-10', 'group' => $group])
            ->assertRedirect('/money/closing/i'.Invoice::first()->id);
        $this->assertSame($this->admin->id, Invoice::first()->sent_by);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/i'.Invoice::first()->id))->assertOk()
            ->assertSee('Оплачен')->assertSee('Отменить отправку');
    }

    /**
     * Прошлый документ ушёл по-старому (05.11.2026, владелец: «сверю со старыми актами и прожму, что отправлено»): «Отправили
     * сами» — свой номер из архива и день; занятый номер — ошибкой у поля. Счёт-реестр открывается страницей документа со
     * всеми ТС.
     */
    public function test_marked_sent_with_archive_number_and_day(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/draft/fix'), ['month' => '2026-10', 'group' => $group, 'code' => '20261102-07', 'sent_on' => '2026-11-02']);
        $invoice = Invoice::firstOrFail();
        $this->assertSame('20261102-07', $invoice->code);
        $this->assertSame('2026-11-02', $invoice->issued_at->toDateString());
        $this->assertSame('2026-11-02', $invoice->sent_at->toDateString());
        $this->assertTrue($invoice->due_at->gt($invoice->issued_at));

        $this->actingAs($this->admin)->get(Surface::Park->url('/money/invoices/'.$invoice->id))->assertRedirect('/money/closing/i'.$invoice->id);
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/i'.$invoice->id))->assertOk()
            ->assertSee('data-detail-key="'.$this->vehicle->id.'"', false)->assertSee('Отменить отправку')->assertSee('SGZA0000933697D', false);

        // Тот же номер второй раз — ошибка у поля, ничего не записано.
        Charge::create(['party_id' => $this->vendor->party_id, 'vehicle_id' => $this->vehicle->id, 'kind' => ChargeKind::Tow, 'title' => 'Подача эвакуатора',
            'qty' => 1, 'unit' => 'pc', 'price' => 16000, 'amount' => 16000, 'period_from' => '2026-10-03', 'created_by' => $this->admin->id]);
        $tow = Closing::items($month)->first(fn ($i) => $i['tow']);
        $this->actingAs($this->admin)->from(Surface::Park->url('/money/closing'))
            ->post(Surface::Park->url('/money/draft/fix'), ['month' => '2026-10', 'group' => Closing::groupOf($tow), 'code' => '20261102-07', 'sent_on' => '2026-11-02'])
            ->assertSessionHasErrors('code');
        $this->assertSame(1, Invoice::count());

        // «···» → «Отменить отправку»: номер освобождается, документ снова живой.
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/invoices/'.$invoice->id.'/void'));
        $this->assertSame(InvoiceState::Void, $invoice->fresh()->state);
        $this->assertNotNull(Closing::draft($month, $group));
    }

    /** Отмеченный задним числом с прошедшим сроком — просрочка отмечена молча: часы не шлют «просрочен» за всю историю. */
    public function test_back_dated_document_does_not_alarm_overdue(): void
    {
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $invoice = app(FixClosingDocument::class)($month, $group, $this->admin, null, '20261001-01', Carbon::parse('2026-10-01'));
        $this->assertNotNull($invoice->fresh()->overdue_at);
        $this->assertSame(0, app(TickInvoices::class)());
    }

    public function test_rgs_form_gives_act_and_appendix(): void
    {
        $this->vendor->update(['act_form' => ActForm::Rgs]);
        $month = Carbon::parse('2026-10-01');
        $invoice = app(FixClosingDocument::class)($month, Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first(), $this->admin);
        $files = $invoice->fresh()->getMedia('act')->pluck('file_name')->sort()->values()->all();
        $this->assertCount(2, $files);
        $this->assertStringEndsWith('.docx', $files[0]);
        $this->assertStringEndsWith('.xlsx', $files[1]);
    }

    /**
     * Сверка → бухгалтер → страховая (04.12.2026, владелец: исправленное по ответу страховой — не ей, а бухгалтеру Пауну; его
     * УПД — страховой). На сверку — номер и дата 1-го числа закрепляются за документом (10.12.2026); бухгалтеру — документ закреплён, страховой не ушёл («у бухгалтера»); его ответ
     * с PDF — «УПД готов»; «Отправить страховой» — УПД вложением, отправка ставит `sent_at` тем же номером.
     */
    public function test_review_then_accountant_then_insurer(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        Storage::fake(\App\Mail\Parts::CACHE_DISK);
        \App\Mail\Account::create(['slug' => 'storage', 'title' => 'Стоянка', 'email' => 'storage@xcar.test', 'scope' => \App\Mail\Scope::Park, 'imap_host' => 'imap.test',
            'imap_username' => 'storage@xcar.test', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'storage@xcar.test', 'smtp_password' => 'x']);
        config(['xcar.accountant' => 'buh@regfile.test']);
        $month = Carbon::parse('2026-10-01');
        // У ИП без НДС счёта-фактуры нет (Паун, 04.12.2026): бухгалтеру — только у ПРАЙМ.
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/'.ClosingDoc::liveKey($month, $group)))->assertOk()->assertDontSee('Счёт и акт на УПД');
        $this->vendor->update(['park_seller' => Seller::Prime]);
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $key = '2026-10|'.$group;
        $this->actingAs($this->admin);

        // На сверку — с номером 1-го числа; отправка закрепляет его, документ не записывается.
        $review = $this->get(Surface::Park->url('/mail/new?'.http_build_query(['closing' => $key, 'review' => 1, 'send' => 'both'])), ['Turbo-Frame' => 'letters-frame'])->assertOk();
        $review->assertSee('20261101-01')->assertSee('name="closing_review"', false);
        $this->post(Surface::Park->url('/mail'), ['account' => 'storage', 'to' => 'schet@ins.test', 'subject' => 'Отчет-акт на сверку', 'body' => 'На сверку',
            'closing' => $key, 'closing_review' => 1, 'closing_label' => '№ 20261101-01', 'closing_send' => 'both', 'closing_thread' => $key])->assertSessionHasNoErrors();
        $this->assertSame(0, Invoice::count());
        $this->assertSame('20261101-01', ClosingText::sole()->code);
        $files = \App\Mail\Message::latest('id')->first()->attachments()->pluck('filename')->all();
        $this->assertContains('Счет 20261101-01.pdf', $files);

        // Бухгалтеру: адрес бухгалтера, письмо закрепляет документ, страховой не ушёл.
        $compose = $this->get(Surface::Park->url('/mail/new?'.http_build_query(['closing' => $key, 'accountant' => 1])), ['Turbo-Frame' => 'letters-frame'])->assertOk();
        $compose->assertSee('buh@regfile.test')->assertSee('name="closing_accountant"', false)->assertSee('Счета фактуры');
        $this->post(Surface::Park->url('/mail'), ['account' => 'storage', 'to' => 'buh@regfile.test', 'subject' => 'УПД № 20261101-01', 'body' => 'Просьба сделать УПД',
            'closing' => $key, 'closing_label' => '№ 20261101-01', 'closing_send' => 'both', 'closing_thread' => $key, 'closing_accountant' => 1])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $this->assertSame('20261101-01', $invoice->code);
        $this->assertSame('2026-11-01', $invoice->actDate()->toDateString());
        $this->assertNull($invoice->sent_at);
        $this->assertNotNull($invoice->accountant_sent_at);
        $this->assertSame('accountant', ClosingDoc::find('i'.$invoice->id)->state);

        // Ответ бухгалтера с PDF в той же ветке — «УПД готов».
        $sent = $invoice->accountantMessage;
        $reply = \App\Mail\Message::create(['account_id' => $sent->account_id, 'thread_id' => $sent->thread_id, 'direction' => 'in', 'subject' => 'Re: '.$sent->subject,
            'from_email' => 'buh@regfile.test', 'date_at' => now()->addHour(), 'has_attachments' => true, 'attachments_count' => 1]);
        Storage::disk(\App\Mail\Parts::CACHE_DISK)->put('mail/upd.pdf', '%PDF-1.4 upd');
        \App\Mail\Attachment::create(['message_id' => $reply->id, 'filename' => 'УПД (статус 1) № 20261105-01.pdf', 'mime' => 'application/pdf', 'size' => 12, 'path' => 'mail/upd.pdf', 'is_inline' => false, 'position' => 0]);
        $this->assertSame('upd', ClosingDoc::find('i'.$invoice->id)->state);
        $this->get(Surface::Park->url('/money/closing/i'.$invoice->id))->assertOk()->assertSee('УПД готов')->assertSee('Отправить страховой');

        // Страховой: УПД вложением, отправка ставит `sent_at`, номер тот же.
        $this->get(Surface::Park->url('/mail/new?'.http_build_query(['closing' => $key, 'replaces' => $invoice->id, 'send' => 'both', 'upd' => 1])), ['Turbo-Frame' => 'letters-frame'])->assertOk()
            ->assertSee('УПД (статус 1) № 20261105-01.pdf')->assertSee('Направляем УПД')->assertDontSee('buh@regfile.test');
        $this->post(Surface::Park->url('/mail'), ['account' => 'storage', 'to' => 'schet@ins.test', 'subject' => 'Счёт', 'body' => 'Направляем',
            'closing' => $key, 'closing_replaces' => $invoice->id, 'closing_label' => '№ 20261101-01', 'closing_send' => 'both', 'closing_thread' => $key])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertNotNull($invoice->sent_at);
        $this->assertSame('20261101-01', $invoice->code);
        $this->assertSame(1, Invoice::count());
    }

    /**
     * Правки страховой к отчёт-акту (04.12.2026, `ReportCorrections`): их xlsx (наш отчёт-акт с правками) и текст письма — правки
     * строками; «Внести» — те же двери, что в карточке ТС. Ошибка дорогая: машина «на стоянке» не попадала в счёт месяца.
     */
    public function test_insurer_corrections_from_letter(): void
    {
        Storage::fake(\App\Mail\Parts::CACHE_DISK);
        // Как Альфа СПб: счёт по выдаче, номер убытка «7892/046/05270/26».
        $this->vendor->update(['billing_cadence' => Cadence::Release]);
        $this->vehicle->update(['released_at' => '2026-10-20 12:00', 'state' => VehicleState::Released]);
        $stored = Vehicle::create(['vendor_id' => $this->vendor->id, 'yard_id' => $this->vehicle->yard_id, 'state' => VehicleState::Stored, 'accepted_at' => '2026-10-05 10:00',
            'vin' => 'XW8ZZZ61ZHG035221', 'ref' => '7892/046/05270/26', 'category' => 'passenger']);
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $ours = \App\Billing\Acts\ReportCorrections::ours($month, $group)->first();
        $xlsx = \App\Billing\Acts\ReportSheet::build(['number' => '1', 'period' => 'октябрь'], [[
            'vin' => 'XW8ZZZ61ZHG035999', 'accepted' => Carbon::parse('2026-10-01'), 'released' => Carbon::parse('2026-10-20'), 'ref' => $this->vehicle->ref,
            'policy' => 'POL-1', 'plate' => '', 'car' => '', 'service' => 'ХРАНЕНИЕ', 'amount' => $ours['amount']]]);
        $account = \App\Mail\Account::create(['slug' => 'storage', 'title' => 'Стоянка', 'email' => 'storage@xcar.test', 'scope' => \App\Mail\Scope::Park, 'imap_host' => 'imap.test',
            'imap_username' => 'storage@xcar.test', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'storage@xcar.test', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account->id, 'subject' => 'RE: отчет-акт', 'closing_key' => '2026-10|'.$group, 'last_message_at' => now()]);
        $letter = \App\Mail\Message::create(['account_id' => $account->id, 'thread_id' => $thread->id, 'direction' => 'in', 'subject' => 'RE: отчет-акт', 'from_email' => 'ins@ins.test',
            'date_at' => now(), 'text_body' => "Во вложении с корректировкой. И нужно добавить ТС:\r\n\r\n".$stored->ref."\r\n\r\nавто\r\n\r\n05.10.2026\r\n\r\n25.10.2026\r\nFrom: XCar"]);
        Storage::disk(\App\Mail\Parts::CACHE_DISK)->put('mail/their.xlsx', file_get_contents($xlsx));
        \App\Mail\Attachment::create(['message_id' => $letter->id, 'filename' => 'Отчет-акт октябрь.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'size' => 1, 'path' => 'mail/their.xlsx', 'is_inline' => false, 'position' => 0]);

        $fix = \App\Billing\Acts\ReportCorrections::for($letter->fresh());
        $items = collect($fix->items);
        $this->assertSame(['field vin', 'field policy', 'add'], $items->map(fn ($x) => trim($x['kind'].' '.($x['kind'] === 'field' ? $x['field'] : '')))->all());
        $this->assertGreaterThan(0, $items->firstWhere('kind', 'add')['delta']);

        $this->actingAs($this->admin)->get(Surface::Park->url('/money/corrections/'.$letter->id))->assertOk()->assertSee('XW8ZZZ61ZHG035999')->assertSee('у нас на стоянке');
        $this->actingAs($this->admin)->post(Surface::Park->url('/money/corrections/'.$letter->id), ['ids' => $items->pluck('id')->all()])->assertRedirect();
        $this->assertSame('XW8ZZZ61ZHG035999', $this->vehicle->fresh()->vin);
        $this->assertSame('POL-1', $this->vehicle->fresh()->policy_no);
        $this->assertSame('2026-10-25', $stored->fresh()->released_at->toDateString());
        $this->assertSame(VehicleState::Released, $stored->fresh()->state);
    }

    /** Документы по ЭДО (04.12.2026, Альфа Москва — Сергей подписывает сам): финального письма нет, «Подписали в ЭДО» — день и канал. */
    public function test_edo_vendor_signs_instead_of_final_letter(): void
    {
        $this->vendor->update(['billing_edo' => true]);
        $month = Carbon::parse('2026-10-01');
        $group = Closing::items($month)->map(fn ($i) => Closing::groupOf($i))->first();
        $this->actingAs($this->admin)->get(Surface::Park->url('/money/closing/'.ClosingDoc::liveKey($month, $group)))->assertOk()
            ->assertSee('Подписали в ЭДО')->assertDontSee('Финальный')->assertSee('На сверку');
        $this->post(Surface::Park->url('/money/draft/fix'), ['month' => '2026-10', 'group' => $group, 'sent_on' => '2026-11-04', 'edo' => 1])->assertRedirect();
        $invoice = Invoice::firstOrFail();
        $this->assertSame('edo', $invoice->sent_via);
        $this->assertSame('2026-11-04', $invoice->sent_at->toDateString());
        $this->assertSame(['20261101-01', '2026-11-01'], [$invoice->code, $invoice->issued_at->toDateString()]);
        $this->get(Surface::Park->url('/money/closing/i'.$invoice->id))->assertOk()->assertSee('Подписан в ЭДО');
    }
}
