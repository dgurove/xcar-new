<?php

namespace Tests\Feature;

use App\Mail\Account;
use App\Mail\Direction;
use App\Mail\Message;
use App\Mail\Scope;
use App\Notifications\OfferPublishedNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\LapseRefused;
use App\Offers\Actions\PlaceBid;
use App\Offers\Bid;
use App\Offers\BidState;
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
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Отказ менеджера (19.11.2026, начальник): есть резерв — машина ждёт админа во вкладке «Менеджер отказался», никого не зовём;
 * нет — сутки в продаже всем, никто не подтвердил — в архив и поставщику «не актуально». Ошибка молчалива и дорога: машина
 * висит, поставщику никто не пишет.
 */
class RefusalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-19 12:00', 'Europe/Moscow'));
        config(['xcar.telegram.token' => '', 'xcar.mercure.hub' => '']);
        Queue::fake();
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        // Сутки и «не актуально» после отказа — только у Т-Страхования (`refusal_not_actual`, 06.12.2026): прежние проверки — его.
        $this->vendor = Vendor::create(['name' => 'Альфа тест', 'refusal_not_actual' => true]);
        app(ApplyPreset::class)($this->vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        Account::create(['slug' => 'deal', 'title' => 'Сделки', 'email' => 'deal@xcar.test', 'scope' => Scope::Offers, 'imap_host' => 'imap.test',
            'imap_username' => 'deal@xcar.test', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'deal@xcar.test', 'smtp_password' => 'x']);
    }

    /** Машина на «Согласии менеджера» у $taker; $others подтвердили и остались резервом. */
    private function atConsent(User $taker, array $others = []): array
    {
        $offer = Offer::create(['vendor_id' => $this->vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay(), 'contact_email' => 'claims@alfa.test']);
        $offer->forceFill(['state' => OfferState::Open, 'no_brand' => true])->save();
        $offer->forceFill(['number' => 2611990000 + $offer->id])->save();
        // Готова к продаже (марки нет — прицеп, кадр есть): иначе возврат в приём остановит «не хватает: марка, фото».
        $offer->addMedia(UploadedFile::fake()->image('1.jpg', 400, 300))->toMediaCollection('photos');
        foreach ([$taker, ...$others] as $m) {
            $offer->viewers()->create(['user_id' => $m->id, 'opens_at' => now()]);
        }
        app(EnterStage::class)($offer, Stage::where('workflow_id', $this->vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        foreach ($others as $m) {
            app(PlaceBid::class)($offer->fresh(), $m, 1000000);
        }
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $taker, 1000000), $this->admin, scheme: DealScheme::Prime);
        $this->supplierTold($offer);
        app(TakeExit::class)($offer->fresh(), $this->position($offer)->stage->exits->firstWhere('label', 'Поставщик согласовал'), Actor::Staff, $this->admin);
        $this->assertSame('Согласие менеджера', $this->position($offer)->stage->name);

        return [$offer, $deal];
    }

    private function position(Offer $offer): Position
    {
        return Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage.exits.to')->firstOrFail();
    }

    private function refuse(Offer $offer, User $manager): void
    {
        $exit = $this->position($offer)->stage->exits->first(fn ($x) => $x->isRetreat());
        $this->actingAs($manager)->post('/deals/'.$offer->fresh()->deal->id.'/reply', ['exit' => $exit->id])->assertSessionHasNoErrors();
    }

    private function manager(string $phone): User
    {
        return User::create(['name' => 'Менеджер '.$phone, 'phone' => $phone, 'roles' => [Role::Manager], 'approved_at' => now()]);
    }

    public function test_refusal_with_reserve_waits_for_admin(): void
    {
        [$roman, $denis] = [$this->manager('79000000002'), $this->manager('79000000003')];
        [$offer, $deal] = $this->atConsent($roman, [$denis]);
        Notification::fake();

        $this->refuse($offer, $roman);

        $offer = $offer->fresh();
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNotNull($offer->refused_at);
        $this->assertNull($offer->lapse_since);
        $this->assertTrue($offer->bids_close_at->lte(now()));
        $this->assertSame('refused', $deal->fresh()->close_reason);
        $this->assertSame(BidState::Active, $offer->bids()->where('user_id', $denis->id)->first()->state);
        Notification::assertNotSentTo($denis, OfferPublishedNotice::class);
        // Часы не трогают: решает админ.
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(0, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Open, $offer->fresh()->state);
    }

    public function test_admin_returns_refused_to_sale_with_lapse(): void
    {
        [$roman, $denis] = [$this->manager('79000000002'), $this->manager('79000000003')];
        [$offer] = $this->atConsent($roman, [$denis]);
        $this->refuse($offer, $roman);
        $this->assertSame('Отказ от сделки', $offer->fresh()->crmTab($this->admin));
        Carbon::setTestNow(now()->addMinutes(10));

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/refused-resale', ['hours' => 24])->assertSessionHasNoErrors()->assertRedirect();
        $offer = $offer->fresh();
        $this->assertNotNull($offer->lapse_since);
        $this->assertSame('2026-11-20 12:10', $offer->bids_close_at->format('Y-m-d H:i'));
        $this->assertSame('Есть подтверждения', $offer->crmTab($this->admin));

        // Резерв Дениса был до возврата — не «новое» подтверждение: через сутки снимаем и пишем поставщику.
        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->assertSame(1, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
        $this->assertSame(BidState::Declined, $offer->bids()->where('user_id', $denis->id)->first()->state);
        $this->assertSame(1, Message::where('direction', Direction::Out)->count());
    }

    public function test_refusal_without_reserve_lapses_with_letter(): void
    {
        $roman = $this->manager('79000000002');
        [$offer] = $this->atConsent($roman);

        $this->refuse($offer, $roman);

        $offer = $offer->fresh();
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNotNull($offer->lapse_since);
        $this->assertSame('2026-11-20 12:00', $offer->bids_close_at->format('Y-m-d H:i'));
        $this->assertSame(0, app(LapseRefused::class)->due());

        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->assertSame(1, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
        $letter = Message::where('direction', Direction::Out)->latest('id')->first();
        $this->assertNotNull($letter);
        $this->assertStringContainsString('не актуальна', strip_tags((string) $letter->html_body));
        $this->assertSame(0, app(LapseRefused::class)->due());
    }

    /**
     * Поставщик без «не актуально» (06.12.2026, владелец: «альфе нет, в продажу на максимальный срок»): после отказа — обычная
     * продажа на неделю (срок поставщика), без авто-снятия и письма; машина на нашей стоянке — без срока, до заявки на выдачу.
     */
    public function test_refusal_without_letter_sells_a_week_or_two_on_our_park(): void
    {
        $this->vendor->update(['refusal_not_actual' => false, 'sale_days' => 7, 'sale_park_open' => true]);
        $roman = $this->manager('79000000002');
        [$offer] = $this->atConsent($roman);
        $this->refuse($offer, $roman);

        $offer = $offer->fresh();
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNull($offer->lapse_since);
        $this->assertNull($offer->refused_at);
        $this->assertSame('2026-11-26 17:00', $offer->bids_close_at->format('Y-m-d H:i'));
        $this->assertNotSame('Отказ от сделки', $offer->crmTab($this->admin));
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(0, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Open, $offer->fresh()->state);
        $this->assertSame(0, Message::where('direction', Direction::Out)->count());

        // Та же машина на нашей стоянке — 2 недели (21.12.2026; до того без срока).
        $yard = \App\Park\Yard::create(['name' => 'Стоянка', 'is_active' => true, 'settlement_id' => \App\Park\City::main()]);
        $vehicle = \App\Park\Vehicle::create(['vendor_id' => $this->vendor->id, 'yard_id' => $yard->id, 'state' => \App\Park\VehicleState::Stored,
            'accepted_at' => now(), 'vin' => 'XW8ZZZ61ZHG035221', 'ref' => 'Z691/046/00001/26', 'category' => 'passenger']);
        \Illuminate\Support\Facades\DB::table('offers')->where('id', $offer->id)->update(['car_id' => $vehicle->car_id]);
        $this->assertTrue(\App\Offers\SaleTerm::untilRelease($offer->fresh()));
        $this->assertSame(now()->startOfDay()->addDays(\App\Offers\SaleTerm::PARK_DAYS)->format('Y-m-d').' 17:00', \App\Offers\SaleTerm::closeAt($offer->fresh(), now())->format('Y-m-d H:i'));
    }

    /** Вернули до 06.12.2026 (сутки и «не актуально» у любого): у вендора без «не актуально» часы не снимают и не пишут. */
    public function test_old_lapse_of_other_vendor_is_released_not_archived(): void
    {
        $roman = $this->manager('79000000002');
        [$offer] = $this->atConsent($roman);
        $this->refuse($offer, $roman);
        $this->assertNotNull($offer->fresh()->lapse_since);
        $this->vendor->update(['refusal_not_actual' => false, 'sale_days' => 7]);

        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->assertSame(0, app(LapseRefused::class)->due());
        $offer = $offer->fresh();
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNull($offer->lapse_since);
        $this->assertNull($offer->refused_at);
        $this->assertSame('2026-11-27 17:00', $offer->bids_close_at->format('Y-m-d H:i'));
        $this->assertSame(0, Message::where('direction', Direction::Out)->count());
    }

    public function test_new_bid_during_lapse_keeps_car(): void
    {
        [$roman, $denis] = [$this->manager('79000000002'), $this->manager('79000000003')];
        [$offer] = $this->atConsent($roman);
        $offer->viewers()->firstOrCreate(['user_id' => $denis->id], ['opens_at' => now()]);

        $this->refuse($offer, $roman);
        Carbon::setTestNow(now()->addHour());
        app(PlaceBid::class)($offer->fresh(), $denis, 1000000);
        Carbon::setTestNow(now()->addDay());

        $this->assertSame(0, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Open, $offer->fresh()->state);
        $this->assertNull($offer->fresh()->lapse_since);
        $this->assertSame(0, Message::where('direction', Direction::Out)->count());
    }

    /** Сделка после «Беру в работу» (03.12.2026): отказаться менеджер уже не может — только админ «Отказ от сделки…». */
    private function taken(User $taker, array $others = []): array
    {
        [$offer, $deal] = $this->atConsent($taker, $others);
        $take = $this->position($offer)->stage->exits->firstWhere('label', 'Беру в работу');
        $this->actingAs($taker)->post('/deals/'.$deal->id.'/reply', ['exit' => $take->id])->assertSessionHasNoErrors();
        $this->assertNotSame('Согласие менеджера', $this->position($offer)->stage->name);

        return [$offer->fresh(), $deal->fresh()];
    }

    private const WHY = ['why' => 'buyer', 'note' => 'подорожала', 'say' => 'Отказ согласован'];

    public function test_refuse_later_waits_in_tab_with_reason(): void
    {
        $roman = $this->manager('79000000002');
        [$offer, $deal] = $this->taken($roman);

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/refuse', ['refuse' => self::WHY, 'next' => 'later', 'hours' => 24])
            ->assertSessionHasNoErrors()->assertRedirect();

        $deal = $deal->fresh();
        $this->assertNotNull($deal->cancelled_at);
        $this->assertSame('refused', $deal->close_reason);
        $this->assertSame('Покупатель отказался, подорожала', $deal->close_note);
        $offer = $offer->fresh();
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNotNull($offer->refused_at);
        $this->assertNull($offer->lapse_since);
        // Приём закрыт и маршрутом не открылся снова на 3 дня (`EnterStage`).
        $this->assertTrue($offer->bids_close_at->lte(now()));
        $this->assertSame('Отказ от сделки', $offer->crmTab($this->admin));
        $this->assertTrue($offer->events()->where('payload->text', 'like', 'Отказ от сделки (%): покупатель отказался, подорожала')->exists());
        $this->assertTrue(\App\Chats\Message::whereHas('chat', fn ($c) => $c->where('offer_id', $offer->id)->where('user_id', $roman->id))->where('text', 'Отказ согласован')->exists());
        // Ни часы приёма, ни авто-снятие машину не трогают: ждёт админа.
        Carbon::setTestNow(now()->addDays(2));
        app(\App\Offers\Actions\ReturnClosedToRated::class)();
        $this->assertSame(0, app(LapseRefused::class)->due());
        $this->assertSame(OfferState::Open, $offer->fresh()->state);
        $this->assertSame(0, Message::where('direction', Direction::Out)->count());

        // Потом «Вернуть в продажу» с плашки вкладки — как обычный отказ.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/refused-resale', ['hours' => 6])->assertSessionHasNoErrors();
        $this->assertNotNull($offer->fresh()->lapse_since);
    }

    public function test_refuse_gives_reserve_with_reason(): void
    {
        [$roman, $denis] = [$this->manager('79000000002'), $this->manager('79000000003')];
        [$offer, $deal] = $this->taken($roman, [$denis]);
        $bid = $offer->bids()->where('user_id', $denis->id)->firstOrFail();

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/confirmations/'.$bid->id.'/accept',
            ['to' => 'deal', 'supplier_vat' => 0, 'scheme' => DealScheme::Prime->value, 'scheme_ok' => 1, 'refuse' => ['why' => 'manager', 'note' => '', 'say' => '']])
            ->assertSessionHasNoErrors();

        $this->assertSame('refused', $deal->fresh()->close_reason);
        $this->assertSame('Менеджер отказался', $deal->fresh()->close_note);
        $this->assertSame($denis->id, $offer->fresh()->deal->buyer_id);
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);
        // Отказавшийся в резерв не встаёт и из отклонённых не возвращается (28.12.2026).
        $refused = Bid::findOrFail($deal->bid_id);
        $this->assertSame(BidState::Declined, $refused->state);
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/confirmations/'.$refused->id.'/restore')->assertSessionHasErrors('state');
        // Сообщение пустое — в чат не пишем.
        $this->assertFalse(\App\Chats\Message::whereHas('chat', fn ($c) => $c->where('offer_id', $offer->id)->where('user_id', $roman->id))->where('text', 'Отказ согласован')->exists());
    }

    /** Отдали другому (28.12.2026, Camry 2612256050): подтверждение прежнего — в резерв или отклонить, отклонённое можно вернуть. */
    public function test_handover_keeps_previous_bid_in_reserve_or_declines(): void
    {
        [$roman, $denis] = [$this->manager('79000000002'), $this->manager('79000000003')];
        [$offer, $deal] = $this->taken($roman, [$denis]);
        $mine = Bid::findOrFail($deal->bid_id);
        $his = $offer->bids()->where('user_id', $denis->id)->firstOrFail();
        $crm = 'http://crm.xcar.localhost';
        $give = fn (Bid $b, array $more = []) => $this->actingAs($this->admin)->post($crm.'/confirmations/'.$b->id.'/accept',
            ['to' => 'deal', 'supplier_vat' => 0, 'scheme' => DealScheme::Prime->value, 'scheme_ok' => 1] + $more)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($crm.'/offers/'.$offer->number)->assertOk()->assertSee('name="previous" value="reserve"', false);
        $give($his);
        $this->assertSame([BidState::Active, BidState::Accepted], [$mine->fresh()->state, $his->fresh()->state]);
        $this->assertSame([900000, null], [$mine->fresh()->cost, $mine->fresh()->decided_at]);
        $this->assertSame($denis->id, $offer->fresh()->deal->buyer_id);
        // Прежний менеджер о чужой сделке не узнаёт: ни имени, ни записи «Истории».
        $this->flushSession(); // тост админа — в общей сессии теста
        $this->actingAs($roman)->get(\App\Support\Surface::Site->url('/deals?view=bids'))->assertOk()->assertDontSee('резерв')->assertDontSee($denis->name);
        $this->assertTrue($offer->events()->where('payload->reserve', true)->firstOrFail()->adminOnly());
        $this->actingAs($this->admin)->get($crm.'/offers/'.$offer->number)->assertSee('Резерв')->assertSee('В резерве: '.$roman->name);

        // Обратно ему — тем же «Отдать…», второго нажатия не нужно; теперь прежнее отклоняем.
        $give($mine->fresh(), ['previous' => 'decline']);
        $this->assertSame([BidState::Accepted, BidState::Declined], [$mine->fresh()->state, $his->fresh()->state]);

        $this->actingAs($roman)->post($crm.'/confirmations/'.$his->id.'/restore');
        $this->assertSame(BidState::Declined, $his->fresh()->state);
        $this->actingAs($this->admin)->get($crm.'/offers/'.$offer->number)->assertSee('Вернуть в резерв');
        $this->actingAs($this->admin)->post($crm.'/confirmations/'.$his->id.'/restore')->assertSessionHasNoErrors();
        $this->assertSame(BidState::Active, $his->fresh()->state);
        $this->actingAs($this->admin)->post($crm.'/confirmations/'.$his->id.'/restore')->assertSessionHasErrors('state');

        // Новая цена тому же менеджеру: второе подтверждение рядом со сделкой не остаётся.
        $this->actingAs($this->admin)->post($crm.'/offers/'.$offer->number.'/give', ['to' => 'deal', 'manager_id' => $roman->id, 'amount' => 1100000,
            'supplier_vat' => 0, 'scheme' => DealScheme::Prime->value, 'scheme_ok' => 1])->assertSessionHasNoErrors();
        $this->assertSame($roman->id, $offer->fresh()->deal->buyer_id);
        $this->assertSame(0, $offer->bids()->where('user_id', $roman->id)->where('state', BidState::Active)->count());
    }

    public function test_refuse_drop_archives_after_letter_only(): void
    {
        $roman = $this->manager('79000000002');
        [$offer, $deal] = $this->taken($roman);
        $refuse = app(\App\Offers\Actions\RefuseDeal::class);

        $this->assertSame('Не выбрана причина отказа', \App\Offers\Actions\RefuseDeal::dropError($offer, null, $this->admin));
        $this->assertNull(\App\Offers\Actions\RefuseDeal::dropError($offer, self::WHY, $this->admin));
        $this->assertSame('Отказ от этой сделки так не оформить', \App\Offers\Actions\RefuseDeal::dropError($offer, self::WHY, $roman));
        // Письмо ушло (`MailController::send` → `drop`): сделка отменена с причиной, машина в архиве.
        $refuse->drop($offer, $this->admin, self::WHY);

        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
        $this->assertSame('refused', $deal->fresh()->close_reason);
        $this->assertNotNull($deal->fresh()->cancelled_at);
    }

    public function test_refuse_letter_sends_and_archives(): void
    {
        $roman = $this->manager('79000000002');
        [$offer, $deal] = $this->taken($roman);
        $letter = ['account' => 'deal', 'to' => 'claims@alfa.test', 'subject' => 'Тест', 'body' => '<div>Не актуально</div>', 'offer' => $offer->id, 'refuse_drop' => 1];
        $sent = fn () => Message::where('direction', Direction::Out)->count();
        $before = $sent();

        // Без причины письмо не уходит и сделка цела.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/mail', $letter)->assertSessionHasErrors('body');
        $this->assertSame($before, $sent());
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);
        // Отказ от сделки оформляет и модератор с почтой CRM (08.12.2026, `RefuseDeal::allows`; 10.12.2026 — и письмом: прежде письмо
        // уходило, а сделка оставалась).
        $moderator = User::create(['name' => 'Модератор', 'phone' => '79000000009', 'roles' => [Role::Moderator], 'access' => ['crm.mail'], 'approved_at' => now()]);
        $this->actingAs($moderator)->post('http://crm.xcar.localhost/work/mail', $letter + ['refuse' => self::WHY])->assertSessionHasNoErrors();
        $this->assertSame($before + 1, $sent());
        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
        $this->assertSame('Покупатель отказался, подорожала', $deal->fresh()->close_note);
    }

    public function test_refuse_drop_without_letter(): void
    {
        // «Отказаться…» → «Да, отказаться» (11.12.2026, владелец: «часто письмо писать и не нужно»): без письма, сразу в архив.
        $roman = $this->manager('79000000002');
        [$offer, $deal] = $this->taken($roman);
        $url = 'http://crm.xcar.localhost/offers/'.$offer->number.'/refuse';
        $sent = fn () => Message::where('direction', Direction::Out)->count();
        $before = $sent();

        // Без причины у идущей сделки — нельзя.
        $this->actingAs($this->admin)->post($url, ['next' => 'drop'])->assertSessionHasErrors('refuse');
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);

        $this->actingAs($this->admin)->post($url, ['refuse' => self::WHY, 'next' => 'drop'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
        $this->assertSame('Покупатель отказался, подорожала', $deal->fresh()->close_note);
        $this->assertNotNull($deal->fresh()->cancelled_at);
        $this->assertSame($before, $sent());
        $this->assertTrue($offer->events()->where('payload->text', 'Отказались от машины без письма поставщику')->exists());
    }

    public function test_drop_from_refused_tab_without_letter(): void
    {
        // Плашка вкладки «Отказ от сделки»: сделка уже отменена — причина не нужна.
        $roman = $this->manager('79000000002');
        [$offer] = $this->taken($roman);
        $url = 'http://crm.xcar.localhost/offers/'.$offer->number.'/refuse';
        $this->actingAs($this->admin)->post($url, ['refuse' => self::WHY, 'next' => 'later'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post($url, ['next' => 'drop'])->assertSessionHasNoErrors();
        $this->assertSame(OfferState::Archived, $offer->fresh()->state);
    }

    public function test_no_drop_when_supplier_paid_by_refused_deal(): void
    {
        $roman = $this->manager('79000000002');
        [$offer, $deal] = $this->taken($roman);
        $deal->forceFill(['supplier_paid_at' => now()])->save();
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/refuse', ['refuse' => self::WHY, 'next' => 'later'])->assertSessionHasNoErrors();

        $offer = $offer->fresh();
        $this->assertSame('Отказ от сделки', $offer->crmTab($this->admin));
        $this->assertSame('Поставщику уже заплатили, от машины не отказаться', \App\Offers\Actions\RefuseDeal::dropError($offer, null, $this->admin));
        // И «Отказаться…» без письма — тоже нет.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/refuse', ['next' => 'drop'])->assertSessionHasErrors('refuse');
        $this->assertSame(OfferState::Open, $offer->fresh()->state);
        // И сама дверь под замком: оплата могла прийти после проверки (письмо уже ушло — `MailController` покажет красный тост).
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Offers\Actions\RefuseDeal::class)->drop($offer->fresh(), $this->admin, null, letter: false);
    }
}
