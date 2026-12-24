<?php

namespace Tests\Feature;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Аукцион — свойство сделки (01.12.2026, владелец по 770985/2026: «когда машина уходит на аукцион, это та же самая сделка, просто
 * менеджером выступает Совком»). Молча и дорого: без сделки не было ни данных покупателя, ни счёта, ни ДКП, ни расчёта с поставщиком.
 */
class AuctionDealTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_to_auction_opens_a_deal_that_waits_for_the_buyer(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 217142, 'asking_price' => 320000])->fresh(), $admin, Track::Sale)->fresh();

        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction', ['mode' => 'now'])
            ->assertSessionHasNoErrors()->assertSessionHas('toast', 'На аукционе: сделка, ждём данные покупателя');

        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame('auction', $deal->via);
        $this->assertNull($deal->buyer_id);
        $this->assertNull($deal->contract?->buyer_user_id);
        $this->assertSame(217142, $deal->amount);
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);
        $position = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
        $this->assertSame('Запрос покупателя у поставщика', $position()->stage->name);

        // Во вкладке «На аукцион» и в «Сделках» — «Аукцион» вместо менеджера.
        $this->assertTrue(\App\Http\Admin\OfferController::scopeFor('auction', Offer::query(), true)->whereKey($offer->id)->exists());
        $this->assertSame('Аукцион', $deal->holderWord());

        // На странице — «Указать покупателя», без «Покупатель не найден».
        $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk()
            ->assertSee('Указать покупателя')->assertDontSee('Покупатель не найден');

        // Данные покупателя внесли в обычной шторке — шаг сам уходит на путь сделки.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/buyer-new', ['kind' => 'person'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/contract', ['buyer_id' => 'draft', 'buyer' => [
            'kind' => 'person', 'name' => 'Аллахяров Рустам Ильясович', 'birth_at' => '1997-01-01', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2017-01-01', 'passport_code' => '770-001', 'reg_address' => 'г. Нальчик, ул. Ленина, 1',
        ]])->assertSessionHasNoErrors();
        $this->assertSame('Аллахяров Рустам Ильясович', $deal->fresh()->contract->buyer->party->name);
        $this->assertSame('Забрать автомобиль', $position()->stage->name);
        $this->assertNotNull($deal->fresh()->buyer_party_id);
    }

    /**
     * «На аукцион…» у идущей сделки менеджера (24.12.2026, Алина по 805607/2026): счёт вставал на сумму менеджера, а не
     * договора комиссии. Модератор передаёт сам, прежний счёт аннулируется, сделка — на закупочную; с деньгами по сделке — нельзя.
     */
    public function test_manager_deal_is_transferred_to_auction(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $alina = User::create(['name' => 'Алина', 'phone' => '79000000002', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $roman = User::create(['name' => 'Роман', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 238333, 'asking_price' => 490000])->fresh(), $admin, Track::Sale)->fresh();
        $offer->forceFill(['state' => OfferState::Open, 'published_at' => now(), 'bids_close_at' => now()->addDay()])->save();
        $crm = 'http://crm.xcar.localhost';
        $this->actingAs($admin)->post("$crm/offers/{$offer->number}/give", ['manager_id' => $roman->id, 'user_id' => $roman->id, 'amount' => '490000',
            'commission' => '75500', 'scheme' => 'prime', 'supplier_vat' => '0'])->assertSessionHasNoErrors();
        $was = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->actingAs($alina)->post("$crm/work/deals/{$was->id}/buyer-new", ['kind' => 'person'])->assertSessionHasNoErrors();
        $this->actingAs($alina)->put("$crm/work/deals/{$was->id}/contract", ['buyer_id' => 'draft', 'buyer' => [
            'kind' => 'person', 'name' => 'Аллахяров Рустам Ильясович', 'birth_at' => '1997-01-01', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2017-01-01', 'passport_code' => '770-001', 'reg_address' => 'г. Нальчик, ул. Ленина, 1',
        ]])->assertSessionHasNoErrors();
        $invoice = $was->issuedInvoices()->firstOrFail();
        $this->assertSame(414500, (int) $invoice->total);

        // Пришла оплата — не передать, пока с ней не решили.
        $invoice->forceFill(['paid' => 1000])->save();
        $this->actingAs($alina)->post("$crm/offers/{$offer->number}/auction/transfer")->assertSessionHasErrors('auction');
        $this->assertNull($was->fresh()->cancelled_at);
        $invoice->forceFill(['paid' => 0])->save();

        $this->actingAs($alina)->get("$crm/offers/{$offer->number}")->assertOk()->assertSee('to-auction-'.$offer->number);
        $this->actingAs($alina)->post("$crm/offers/{$offer->number}/auction/transfer", ['say' => 'ТС передано на аукцион'])->assertSessionHasNoErrors();
        $this->assertNotNull($was->fresh()->cancelled_at);
        $this->assertSame(\App\Billing\InvoiceState::Void, $invoice->fresh()->state);
        $deal = Deal::where('offer_id', $offer->id)->active()->firstOrFail();
        $this->assertSame(['auction', 238333, null], [$deal->via, (int) $deal->amount, $deal->buyer_id]);
        $this->assertSame('Запрос покупателя у поставщика', $offer->fresh()->stage()->name);
        $this->assertDatabaseHas('chat_messages', ['text' => 'ТС передано на аукцион']);
    }

    public function test_staff_phone_from_letter_is_not_an_owner_contact(): void
    {
        User::create(['name' => 'Екатерина', 'phone' => '79099119119', 'email' => 'kate@example.test', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $this->assertContains('79099119119', User::staffContacts()['phones']);
    }
    /**
     * Уведомление о покупателе (01.12.2026, владелец: «бесит „Новый покупатель“, отправляется до того, как ввели данные»; «нормально:
     * такая-то сделка, указан такой-то покупатель, менеджер такой-то»). Сообщение о сделке, а не о человеке, и только с именем.
     */
    public function test_buyer_notice_names_the_deal_and_waits_for_a_name(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $lisa = User::create(['name' => 'Лиза', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 217142, 'asking_price' => 320000])->fresh(), $admin, Track::Sale)->fresh();
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction', ['mode' => 'now']);
        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $kinds = fn () => collect(Notification::sent($lisa, \App\Notifications\StaffNotice::class))->map(fn ($n) => $n->kind())->all();

        // Плитка «Физ. лицо» — заготовка без имени: уведомлений нет.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/buyer-new', ['kind' => 'person']);
        $this->assertSame([], $kinds());

        // Данные внесли — одно сообщение о сделке с именем, без «Новый покупатель».
        $this->actingAs($admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/contract', ['buyer_id' => 'draft', 'buyer' => [
            'kind' => 'person', 'name' => 'Аллахяров Рустам Ильясович', 'birth_at' => '1997-01-01', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2017-01-01', 'passport_code' => '770-001', 'reg_address' => 'г. Нальчик, ул. Ленина, 1',
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['StaffNotice:DealBuyer'], $kinds());
        $notice = collect(Notification::sent($lisa, \App\Notifications\StaffNotice::class))->first();
        $this->assertStringStartsWith('Покупатель по сделке: ', $notice->title());
        $this->assertStringContainsString('Рустам Аллахяров', (string) $notice->text());
        $this->assertStringContainsString('Аукцион', (string) $notice->text());
        // Автору — нет.
        $this->assertSame([], collect(Notification::sent($admin, \App\Notifications\StaffNotice::class))->all());
    }
    /** Покупатель по скану — «Новый покупатель» без имени: молчим, ФИО прочиталось — сообщение о сделке. */
    public function test_unnamed_buyer_is_announced_once_named(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $lisa = User::create(['name' => 'Лиза', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 217142, 'asking_price' => 320000])->fresh(), $admin, Track::Sale)->fresh();
        $deal = app(\App\Offers\Actions\SellToOutsideBuyer::class)->open($offer, $admin);
        $party = \App\Billing\Party::create(['kind' => \App\Billing\PartyKind::Person, 'name' => '']);
        $buyer = User::create(['first_name' => \App\Users\Actions\AddPerson::UNNAMED, 'last_name' => '', 'roles' => [Role::Buyer], 'party_id' => $party->id, 'approved_at' => now()]);
        \App\Offers\DealContract::for($deal)->update(['buyer_user_id' => $buyer->id]);
        \App\Notifications\Notify::dealBuyer($deal, $buyer->fresh());
        $this->assertSame([], collect(Notification::sent($lisa, \App\Notifications\StaffNotice::class))->all());

        $party->update(['name' => 'Петров Иван Сергеевич']);
        $sent = collect(Notification::sent($lisa, \App\Notifications\StaffNotice::class));
        $this->assertSame(['StaffNotice:DealBuyer'], $sent->map(fn ($n) => $n->kind())->all());
        $this->assertStringContainsString('Иван Петров', (string) $sent->first()->text());
        $party->update(['name' => 'Петров Иван Сергеевич ']);
        $this->assertCount(1, Notification::sent($lisa, \App\Notifications\StaffNotice::class));
    }

    /**
     * «Отменить аукцион…» (07.12.2026, владелец по ТОНАРу 736723/2026: передали по ошибке, а это сделка Романа на 1 000 000; пришло 950 000 —
     * вознаграждение 50 000 наличными). Без покупателя и денег — снова к подтверждениям; с деньгами — та же сделка становится сделкой менеджера.
     */
    public function test_undo_auction_before_buyer_returns_to_bids(): void
    {
        [$admin, $offer, $bid, , $before] = $this->auctionWithBid();
        $this->assertTrue(\App\Offers\Actions\UndoAuctionTransfer::allows($offer->fresh(), $admin));

        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction/undo')
            ->assertSessionHasNoErrors()->assertSessionHas('toast', 'Аукцион отменён: снова к подтверждениям');

        $offer = $offer->fresh();
        $this->assertSame(OfferState::Draft, $offer->state);
        $this->assertNull($offer->auction_at);
        $this->assertNull($offer->deal()->first());
        $this->assertSame(\App\Offers\BidState::Active, $bid->fresh()->state);
        // Шаг — тот, с которого передали на аукцион.
        $this->assertSame($before, $offer->position(Track::Sale)->stage_id);
    }

    public function test_undo_auction_after_money_makes_it_the_managers_deal(): void
    {
        [$admin, $offer, $bid, $roman] = $this->auctionWithBid();
        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/buyer-new', ['kind' => 'person']);
        $this->actingAs($admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/contract', ['buyer_id' => 'draft', 'buyer' => [
            'kind' => 'person', 'name' => 'Аллахяров Рустам Ильясович', 'birth_at' => '1997-01-01', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2017-01-01', 'passport_code' => '770-001', 'reg_address' => 'г. Нальчик, ул. Ленина, 1',
        ]])->assertSessionHasNoErrors();
        // Покупатель заплатил ПРАЙМу 600 000 — зачётом в сделку.
        $credit = app(\App\Billing\Actions\IssueServiceInvoice::class)(['name' => 'Аллахяров Рустам Ильясович'], $admin, 600000, \App\Billing\ServiceTitle::DEFAULT, $offer->fresh());
        $this->assertSame($deal->id, $credit->credit_deal_id);
        app(\App\Billing\Actions\RecordPayment::class)($credit->fresh(), $admin, 600000, now(), \App\Billing\PaymentSource::Bank);
        $this->assertSame('manager', \App\Offers\Actions\UndoAuctionTransfer::mode($deal->fresh()));

        // Вознаграждение не вписали — сумма сделки минус пришедшее.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction/undo', ['bid' => (string) $bid->id])
            ->assertSessionHasNoErrors()->assertSessionHas('toast', 'Аукцион отменён: сделка '.$roman->shortName());

        $deal = $deal->fresh();
        $this->assertNull($deal->via);
        $this->assertSame($roman->id, $deal->buyer_id);
        $this->assertSame(1000000, $deal->amount);
        $this->assertSame(400000, $deal->commission);
        $this->assertSame(\App\Offers\BidState::Accepted, $bid->fresh()->state);
        $this->assertSame($roman->id, $deal->contract->buyer->manager_id);
        $sale = $deal->issuedInvoices()->where('kind', \App\Billing\ChargeKind::Sale)->where('state', '!=', \App\Billing\InvoiceState::Void)->get();
        $this->assertCount(1, $sale);
        $this->assertEqualsWithDelta(600000, $sale->first()->total, 0.01);
        $this->assertSame(\App\Billing\InvoiceState::Paid, $sale->first()->state);
        $this->assertNotSame(\App\Workflow\WaitsFor::Supplier, Position::where('offer_id', $offer->id)->where('track', Track::Sale)->first()->waits_for);
        $this->assertFalse(\App\Offers\Actions\UndoAuctionTransfer::allows($offer->fresh(), $admin));
    }

    /** @return array{0: User, 1: Offer, 2: \App\Offers\Bid, 3: User, 4: int} */
    private function auctionWithBid(): array
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $roman = User::create(['first_name' => 'Роман', 'last_name' => 'Корабельников', 'phone' => '79000000017', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 846560, 'asking_price' => 1110000])->fresh(), $admin, Track::Sale)->fresh();
        $bid = \App\Offers\Actions\PlaceBid::record($offer, $roman, $admin, 1000000, null, \App\Offers\BidKind::Buyer);
        $before = $offer->position(Track::Sale)->stage_id;
        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction', ['mode' => 'now'])->assertSessionHasNoErrors();
        $this->assertSame('auction', Deal::where('offer_id', $offer->id)->value('via'));

        return [$admin, $offer->fresh(), $bid, $roman, $before];
    }
}
