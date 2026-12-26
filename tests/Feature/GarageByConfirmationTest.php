<?php

namespace Tests\Feature;

use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\VoidInvoice;
use App\Billing\Actions\VoidPayment;
use App\Billing\Invoice;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PaymentSource;
use App\Garage\Actions\AddCost;
use App\Garage\Actions\EnsurePickup;
use App\Garage\Actions\MarkGarageSold;
use App\Garage\Actions\MoveCar;
use App\Garage\Actions\SettleGarageCar;
use App\Garage\Car;
use App\Garage\CarState;
use App\Garage\Cost;
use App\Garage\GaragePayer;
use App\Logistics\Actions\AssignExecutor;
use App\Logistics\Actions\Deliver;
use App\Logistics\Actions\PickUp as LogisticsPickUp;
use App\Logistics\Channel;
use App\Logistics\Point;
use App\Logistics\Transport;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\BidKind;
use App\Offers\CarPlace;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Гараж через подтверждение: гаражная сделка «платим мы» идёт гаражной веткой маршрута и кончается не «Выдан», а «В
 * гараже»; машину везёт вывоз, довёз — подготовка (06.10.2026: «Доставки» нет); продали её покупателю — после его оплаты
 * менеджеру к выплате ровно его расходы плюс вознаграждение, выплатили — расчёт закрыт. Ошибка тут молчалива и дорога
 * (чужая ветка, лишние деньги) — поэтому тест.
 */
class GarageByConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_garage_confirmation_runs_route_to_garage_and_settles_without_payout(): void
    {
        Storage::fake('private');
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Менеджер', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);

        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'garage_allowed' => true, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());

        $bid = app(PlaceBid::class)($offer->fresh(), $manager, null, null, BidKind::Garage);
        $this->assertNull($bid->amount);
        $deal = app(AcceptBid::class)($bid, $admin);
        // С 03.12.2026 плательщика не выбирают (владелец: «„Мы“ — только если мы себе в гараж ставим»): менеджеру — покупатель
        // потом, «Мы» с формы не читается, доли нет.
        $this->assertSame(GaragePayer::Manager, $deal->garage_payer);
        $this->assertTrue($deal->buyerLater());
        $this->assertNull($deal->share);
        // Прежние «платим мы» с менеджером, где поставщику уже платили, — гаражной веткой, как были.
        $deal->forceFill(['garage_payer' => GaragePayer::Us, 'buyer_later' => false])->save();
        $this->assertSame(CarState::Waiting, Car::where('offer_id', $offer->id)->firstOrFail()->state);

        // По маршруту: обычной ветки («Беру в работу») гаражной сделке не видно, гаражная доводит до гаража.
        $this->supplierTold($offer);
        $seen = [];
        for ($i = 0; $i < 10 && ($o = $offer->fresh())->state === OfferState::Sold; $i++) {
            $stage = $o->stage();
            $seen = [...$seen, ...$stage->exitsFor(Actor::Manager, $deal)->pluck('label')];
            $exit = $stage->exitsFor(Actor::Manager, $deal)->first(fn ($e) => $e->label !== 'Отказываюсь');
            $exit
                ? app(TakeExit::class)($o, $exit, Actor::Manager, $manager)
                : app(TakeExit::class)($o, $stage->exitsFor(Actor::Staff, $deal)->first(fn ($e) => ! str_contains($e->label, 'отказал')), Actor::Staff, $admin);
        }
        $this->assertContains('Забираю в гараж', $seen);
        $this->assertNotContains('Беру в работу', $seen);
        $this->assertSame(OfferState::Garage, $offer->fresh()->state);
        $this->assertSame(DealState::Done, $deal->fresh()->state);
        $car = Car::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame(CarState::Waiting, $car->state);
        $this->assertSame(900000, $car->base());

        // Машину везёт вывоз — задача логистики, исполнитель — сам менеджер; «Забрал» к себе в гараж — подготовка.
        app(EnsurePickup::class)($offer->fresh(), $admin, $manager);
        $transport = Transport::openFor($offer);
        $this->assertSame($manager->id, $transport->executor_id);
        app(LogisticsPickUp::class)($transport, ['keys' => 2, 'destination' => 'keeper'], $admin);
        $car->refresh();
        $this->assertSame(CarState::Repair, $car->state);
        app(AddCost::class)($car, ['title' => 'Запчасти', 'amount' => 50000], $manager);
        // Сотрудник ведёт этапы в обе стороны, менеджер — только вперёд своей кнопкой.
        app(MoveCar::class)($car, CarState::Selling, $admin);
        app(MoveCar::class)($car, CarState::Repair, $admin);
        try {
            app(MoveCar::class)($car, CarState::Selling, $manager);
            $this->fail('менеджер через этап не прыгает');
        } catch (ValidationException) {
        }
        // Сделка закрыта — «Готова» ставит сразу в продажу.
        app(MoveCar::class)($car, CarState::Ready, $manager);
        $this->assertSame(CarState::Selling, $car->fresh()->state);
        app(MarkGarageSold::class)($car, ['sold_price' => 1500000], $manager);
        $buyer = Party::create(['kind' => PartyKind::Person, 'name' => 'Покупатель']);
        $invoice = app(SettleGarageCar::class)($car->fresh(), $admin, 70000, $buyer);
        // Покупателю — цена минус расходы менеджера минус его вознаграждение (18.11.2026: выплат менеджеру нет).
        $this->assertEquals(1500000 - 50000 - 70000, $invoice->total);

        app(RecordPayment::class)($invoice->fresh(), $admin, 1380000, null, PaymentSource::Bank);
        $this->assertSame(CarState::Settled, $car->fresh()->state);
        $this->assertSame(0, Invoice::where('direction', 'owed')->count());

        // Счёт покупателю перевыставили — расчёт снова закрывается его оплатой, выплаты нет.
        $buyerInvoice = $car->fresh()->invoice;
        $buyerInvoice->payments()->get()->each(fn ($p) => app(VoidPayment::class)($p, $admin));
        app(VoidInvoice::class)($buyerInvoice->fresh(), $admin);
        $again = app(SettleGarageCar::class)($car->fresh(), $admin, 80000, ['kind' => PartyKind::Person, 'name' => 'Покупатель 2']);
        $this->assertEquals(1500000 - 50000 - 80000, $again->total);
        app(RecordPayment::class)($again->fresh(), $admin, 1370000, null, PaymentSource::Bank);
        $this->assertSame(CarState::Settled, $car->fresh()->state);
        $this->assertSame(0, Invoice::where('direction', 'owed')->count());
    }

    /**
     * Совкомбанк (10.10.2026, владелец: «в гараж совком ваще забирается без оплаты, потом уже при продаже менеджер
     * предлагает цену и мы определяем его комиссию»): после принятия счетов нет, машина едет к менеджеру; довезли — она на
     * подготовке, а сделка ждёт цену. «Продаю» ценой, покупатель от менеджера, вознаграждение от нас — счёт ПРАЙМ
     * покупателю на цену продажи минус вознаграждение (27.10.2026, владелец: «вознаграждение покупатель отдаёт менеджеру
     * сам, мы его не выплачиваем»); закрыли сделку — расчёт по машине закрыт, расхода на закупочную и выплаты нет.
     */
    public function test_sovcombank_garage_picks_up_without_payment_and_sells_through_deal(): void
    {
        Storage::fake('private');
        Notification::fake();
        $admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Филипп Бородин', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $sale = $vendor->fresh()->workflow(Track::Sale);
        $this->assertSame([], $sale->problems());
        $this->assertFalse($sale->stages()->get()->contains(fn ($s) => str_contains($s->name, 'на себя') || str_contains($s->name, 'Уведомили')));

        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'garage_allowed' => true, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $sale->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $bid = app(PlaceBid::class)($offer->fresh(), $manager, null, null, BidKind::Garage);

        $this->actingAs($admin)->post('http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept', ['payer' => 'manager', 'pickup' => 'us'])
            ->assertSessionHasNoErrors();

        $offer->refresh();
        $deal = $offer->deal()->first();
        $this->assertTrue($deal->namesBuyer());
        $this->assertSame('Забрать автомобиль', $offer->stage()->name);
        $this->assertSame(0, Invoice::where('deal_id', $deal->id)->count());
        // Вывоз — задача логистики к менеджеру в гараж (17.10.2026).
        $transport = Transport::openFor($offer);
        $this->assertSame(Point::Keeper, $transport->destination);
        $this->assertSame($manager->id, $offer->keeper()?->id);

        // Наш человек вывез и довёз машину к менеджеру — подготовка, сделка на оплате ждёт от него цену продажи; счетов нет.
        $driver = User::create(['name' => 'Иван Водитель', 'phone' => '79000000003', 'roles' => [Role::Driver], 'approved_at' => now()]);
        app(AssignExecutor::class)($transport, Channel::Staff, $driver, $admin);
        app(LogisticsPickUp::class)($transport->fresh(), ['keys' => 1, 'destination' => 'keeper'], $admin);
        $this->assertSame(1, $offer->fresh()->keys_count);
        app(Deliver::class)($transport->fresh(), $admin);
        $this->assertSame(CarPlace::Keeper, $offer->fresh()->car_place);
        $car = Car::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame(CarState::Repair, $car->state);
        $position = $offer->fresh()->position(Track::Sale);
        $this->assertSame('Оплата счёта', $position->stage->name);
        $this->assertSame(WaitsFor::Manager, $position->waits_for);
        $this->assertSame('price', $deal->fresh()->invoiceGap());
        $this->assertSame(0, Invoice::where('deal_id', $deal->id)->count());

        // Продавать можно, пока сделка идёт: «Готова» — сразу в продажу, «Продаю» ценой.
        app(MoveCar::class)($car, CarState::Ready, $manager);
        $this->assertSame(CarState::Selling, $car->fresh()->state);
        // Тумблер «в сумме» включён (по умолчанию у гаража — сверху, 04.12.2026).
        app(MarkGarageSold::class)($car->fresh(), ['sold_price' => 1500000, 'reward_on_top' => false], $manager);
        $this->assertSame(1500000, (int) $deal->fresh()->amount);
        // Вознаграждение — только руками (07.12.2026, владелец по 819056; до того — по доле менеджера): не назначено.
        $this->assertNull($deal->fresh()->commission);
        $this->assertTrue($deal->fresh()->rewardPending());
        $this->assertSame('buyer', $deal->fresh()->invoiceGap());

        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'],
            'buyer' => ['kind' => 'person', 'name' => 'Покупаев Пётр Петрович', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111',
                'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $manager);
        // ФИО и прописка есть, но вознаграждение не назначено — сначала оно (07.12.2026); назначим 100 000, как в «Цена и
        // вознаграждение», — счёт встанет.
        $this->assertSame('commission', $deal->fresh()->invoiceGap());

        $deal->fresh()->update(['commission' => 100000]);
        app(SyncDealInvoices::class)($deal->fresh(), $admin);
        // Скан паспорта нужен договору, не счёту.
        $this->assertContains('скан паспорта покупателя', DealContract::for($deal->fresh())->missing());
        $this->passportFor($deal->fresh()->contract->buyer);
        $invoice = $deal->fresh()->issuedInvoices()->sole();
        $this->assertSame('Покупаев Пётр Петрович', $invoice->party->name);
        $this->assertEqualsWithDelta(1400000, $invoice->total, 0.01);
        // Счёт — цена продажи минус вознаграждение (1 500 000 − 100 000), одной строкой.
        $this->assertSame([1400000.0], $invoice->charges()->pluck('price')->map(fn ($p) => (float) $p)->all());
        // Договор — на ту же сумму, что счёт (27.10.2026).
        $this->assertSame(1400000, $deal->fresh()->contract->price);
        $this->sendToManager($deal);
        $this->assertNull($offer->fresh()->position(Track::Sale)->waits_for);

        app(RecordPayment::class)($invoice->fresh(), $admin, 1400000, now(), PaymentSource::Bank);
        $this->drive($offer, Track::Sale, $admin, fn (Offer $o) => $o->state !== OfferState::Sold, $manager);
        $this->assertSame(DealState::Done, $deal->fresh()->state);
        $this->assertSame(CarState::Settled, $car->fresh()->state);
        $this->assertFalse($car->fresh()->costs()->where('kind', Cost::SUPPLIER)->exists());
        $this->assertSame(0, Invoice::where('deal_id', $deal->id)->where('direction', 'owed')->where('state', '!=', 'void')->count());

        // «Взяли под себя» (платим мы, без менеджера) у комиссионного — тоже она (28.11.2026): поставщику после оплаты покупателя.
        $ours = (new Deal(['garage_payer' => GaragePayer::Us]))->setRelation('offer', $offer->fresh());
        $this->assertTrue($ours->namesBuyer());
        $this->assertTrue($ours->ownSale());
    }

    /** Жать первые не тупиковые кнопки ветки, пока не выполнится условие. */
    private function drive(Offer $offer, Track $track, User $admin, \Closure $until, ?User $manager = null): void
    {
        for ($i = 0; $i < 20 && ! $until($o = $offer->fresh()); $i++) {
            $position = Position::where('offer_id', $o->id)->where('track', $track)->firstOrFail();
            $branch = $o->deal;
            $stage = $position->stage;
            $no = fn ($e) => ! preg_match('/отказ|не поступила|не найден/u', mb_strtolower($e->label));
            $exit = ($manager ? $stage->exitsFor(Actor::Manager, $branch)->first($no) : null)
                ?? $stage->exitsFor(Actor::Staff, $branch)->first($no);
            $this->assertNotNull($exit, 'нечего нажать на «'.$stage->name.'»');
            app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $manager : $admin);
        }
        $this->assertTrue($until($offer->fresh()), 'не дошли');
    }
}
