<?php

namespace Tests\Feature;

use App\Notifications\ParkPassNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\CancelDeal;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Handover;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Park\Actions\Intake;
use App\Park\Actions\Release;
use App\Park\Pass;
use App\Park\RequestType;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Park\Yard;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Выдача с нашей парковки по сделке XCAR (18.10.2026, владелец): заявка и QR-пропуск встают сами, когда сделке можно
 * забирать; кто заберёт — решает менеджер; отменили сделку — пропуск гаснет. Ошибка здесь — машину отдали не тому или
 * парковка не знает, кому отдавать.
 */
class ParkReleaseByDealTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $keeper;

    private function deal(VehicleState $state = VehicleState::Stored): array
    {
        Storage::fake('private');
        Notification::fake();
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin, Role::ParkAdmin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Менеджер Тест', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->keeper = User::create(['name' => 'Пётр Управляющий', 'phone' => '79000000009', 'roles' => [Role::Parking], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay(),
            'insured_name' => 'Иван Страхователь', 'insured_phone' => '+79001112233']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $yard = Yard::create(['name' => 'Измайловский лес', 'is_active' => true, 'address' => 'ул. Дорофеева, 2А']);
        $vehicle = Vehicle::create(['vendor_id' => $vendor->id, 'yard_id' => $state === VehicleState::Stored ? $yard->id : null, 'state' => $state,
            'accepted_at' => $state === VehicleState::Stored ? now() : null]);
        DB::table('park_vehicles')->where('id', $vehicle->id)->update(['car_id' => $offer->car_id]);
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000), $this->admin, 50000,
            scheme: DealScheme::Insurer, ownerPrice: 900000);
        $this->supplierTold($offer);

        return [$offer->fresh(), $deal, $vehicle->fresh(), $yard];
    }

    /** Шагами маршрута до «Оплата получена»: согласие, «Беру в работу», платёжка, подтверждение. */
    private function paid(Offer $offer, Deal $deal): void
    {
        foreach (['Поставщик согласовал', 'Беру в работу', 'Поставщик сразу выставил счёт', 'Оплатил, документ приложен', 'Оплата получена'] as $label) {
            $o = $offer->fresh();
            $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label && $e->fits($deal->fresh()));
            if (! $exit && $label === 'Поставщик согласовал') {
                continue;
            }
            $this->assertNotNull($exit, 'нет «'.$label.'» на «'.$o->stage()->name.'»');
            app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
        }
    }

    public function test_release_appears_when_paid_and_follows_receiver(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        // До оплаты — ни продажи, ни заявки, ни пропуска.
        app(TakeExit::class)($offer, $offer->stage()->exits->first(fn ($e) => $e->label === 'Поставщик согласовал'), Actor::Staff, $this->admin);
        $this->assertNull($vehicle->fresh()->sold_at);
        $this->assertNull($vehicle->fresh()->dealPass());

        $this->paid($offer, $deal);
        $vehicle->refresh();
        $pass = $vehicle->dealPass();
        $this->assertNotNull($pass);
        $this->assertSame($this->manager->name, $pass->name);
        $this->assertTrue($pass->isConfirmed());
        $this->assertTrue($vehicle->releasesByQr());
        $request = $vehicle->requests()->where('type', RequestType::Release)->first();
        $this->assertSame($deal->id, $request->deal_id);
        $this->assertStringStartsWith('Сделка XCAR', $request->source()['name']);
        Notification::assertSentTo($this->manager, ParkPassNotice::class);
        $h = Handover::for($deal->fresh());
        $this->assertSame('На парковке', $h->where);
        $this->assertStringContainsString('Пётр Управляющий', (string) $h->name);

        // Менеджер отдаёт покупателю: пропуск новый, прежний погашен, заявка с новым контактом.
        $deal->update(['receiver_name' => 'Иван Покупатель', 'receiver_phone' => '+79005556677']);
        app(\App\Offers\Actions\SyncParkRelease::class)($deal->fresh(), $this->manager);
        $this->assertNotNull($pass->fresh()->revoked_at);
        $fresh = $vehicle->fresh()->dealPass();
        $this->assertSame('Иван Покупатель', $fresh->name);
        $this->assertSame('Иван Покупатель', $request->fresh()->contact_name);
        $this->assertSame(1, $vehicle->requests()->where('type', RequestType::Release)->count());

        // На воротах — по этому пропуску: выдана, пропуск погашен, машина у менеджера, сделку можно закрыть.
        app(Release::class)($vehicle->fresh(), $this->keeper, now(), request: $request->fresh(), qr: ['pass' => $fresh->code]);
        $this->assertSame(VehicleState::Released, $vehicle->fresh()->state);
        $this->assertNotNull($fresh->fresh()->used_at);
        $this->assertNull($deal->fresh()->closeBlocker());
    }

    /** Альфа: подписали ДКП, машину выдали у нас по пропуску сделки — шаг «Подписание» закрывается сам (13.11.2026, X6 № 2610041185). */
    public function test_release_at_signing_closes_the_deal(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        foreach (['Договор готов', 'Время согласовано', 'Запись подтверждена'] as $label) {
            $o = $offer->fresh();
            $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label);
            $this->assertNotNull($exit, 'нет «'.$label.'» на «'.$o->stage()->name.'»');
            app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
        }
        $this->assertSame('Подписание', $offer->fresh()->stage()->name);

        $pass = $vehicle->fresh()->dealPass();
        app(Release::class)($vehicle->fresh(), $this->keeper, now(), qr: ['pass' => $pass->code]);

        // Подбор не оплачен — выдача сделку не закрывает, ждём на «Оплате подбора»; оплатили — закрылась сама (25.12.2026, `FeeGate`).
        $this->assertSame('Оплата подбора', $offer->fresh()->stage()->name);
        $fee = $deal->fresh()->issuedInvoices()->get()->first(fn ($i) => $i->remaining() > 0);
        app(\App\Billing\Actions\RecordPayment::class)($fee, $this->admin, $fee->remaining(), now(), \App\Billing\PaymentSource::Bank);
        $this->assertSame(\App\Offers\DealState::Done, $deal->fresh()->state);
    }

    /** Выдали, пока сделка стояла на «Записи» (28.12.2026, Polo 0328/046/01192/26), — договор подписан, шаги и просьбы позади. */
    public function test_release_before_signing_step_passes_signing(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        foreach (['Договор готов', 'Время согласовано'] as $label) {
            $o = $offer->fresh();
            $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label);
            app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
        }
        $this->assertSame('Запись на подписание', $offer->fresh()->stage()->name);
        app(Release::class)($vehicle->fresh(), $this->keeper, now(), to: \App\Park\ReleasedTo::Buyer, qr: ['without' => 'Нет QR']);
        $this->assertSame('Оплата подбора', $offer->fresh()->stage()->name);
        $this->assertNotNull($deal->fresh()->contract_signed_at);
        $this->assertFalse(\App\Offers\Signing::wishDue($deal->fresh()));
        $this->assertSame(0, \App\Offers\ParkHanded::unpaid()->count());
    }

    /** Выдали без нашей оплаты — проверить, кто купил; оплата подтвердилась позже — о дне подписания уже не спрашиваем (0790/046/09216/26). */
    public function test_release_without_payment_asks_staff_then_payment_skips_signing(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        app(Release::class)($vehicle->fresh(), $this->keeper, now()->addMinute(), to: \App\Park\ReleasedTo::Buyer, qr: ['without' => 'Нет QR']);
        $position = $offer->fresh()->position(Track::Sale);
        $this->assertTrue($position->needsUs());
        $this->assertSame('handed-unpaid', $position->todo()['key']);
        $this->assertSame(1, \App\Workflow\Position::query()->needsUs()->where('offer_id', $offer->id)->count());

        $this->paid($offer, $deal);
        $this->assertSame('Оплата подбора', $offer->fresh()->stage()->name);
        $this->assertSame(0, $deal->fresh()->openRequirement()->whereHas('stage', fn ($q) => $q->where('name', 'Время подписания'))->count());
        $this->assertNull($offer->fresh()->position(Track::Sale)->handedUnpaid());
    }

    /** Выдали поставщику, а не покупателю, — не подписание. */
    public function test_release_to_vendor_is_not_signing(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        app(Release::class)($vehicle->fresh(), $this->keeper, now(), to: \App\Park\ReleasedTo::Vendor, qr: ['without' => 'Забрал поставщик']);
        $this->assertSame('Подготовка договора', $offer->fresh()->stage()->name);
    }

    /** Ответы Альфы на запись (тексты с прода): «есть на 13.11 11,12,13» → наше «13:00» → «записали» — запись на 13.11 13:00. */
    public function test_signing_reply_booked_from_our_answer(): void
    {
        [$offer, $deal] = $this->deal();
        $this->paid($offer, $deal);
        foreach (['Договор готов', 'Время согласовано'] as $label) {
            $o = $offer->fresh();
            $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label);
            app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
        }
        $this->assertSame('Запись на подписание', $offer->fresh()->stage()->name);
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'sales',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => '0790/046/09068/26', 'offer_id' => $offer->id]);
        $letter = fn (string $dir, string $text, string $at) => \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id,
            'direction' => $dir, 'from_email' => $dir === 'in' ? 'tkachenkoev@alfastrah.ru' : 'deal@xcar.ru', 'subject' => 'RE: 0790/046/09068/26',
            'text_body' => $text, 'date_at' => now()->addMinutes((int) $at)]);
        $letter('in', 'Добрый день! Есть на '.now()->addDay()->format('d.m.Y').' 11,12,13 На какое записать?', '1');
        $this->assertSame('slots', \App\Offers\SigningReply::of($deal->fresh())->kind);
        // Своё «13:00» с шапкой цитаты: её дата («12.11.2026 13:32») — не день записи (13.11.2026, ошибка на проде).
        $letter('out', "13:00 \nИсходное письмо, ".now()->format('d.m.Y')." 13:32, Ткаченко Евгений Валериевич <tkachenkoev@alfastrah.ru>:\n> Есть на ...", '2');
        $letter('in', 'записали', '3');

        $reply = \App\Offers\SigningReply::of($deal->fresh());
        $this->assertSame('booked', $reply->kind);
        $this->assertSame(now()->addDay()->format('Y-m-d').' 13:00', $reply->at->format('Y-m-d H:i'));
    }

    public function test_old_pass_is_refused_at_the_gate(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        $old = $vehicle->fresh()->dealPass();
        $deal->update(['receiver_name' => 'Иван Покупатель', 'receiver_phone' => '+79005556677']);
        app(\App\Offers\Actions\SyncParkRelease::class)($deal->fresh(), $this->manager);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(Release::class)($vehicle->fresh(), $this->keeper, now(), qr: ['pass' => $old->code]);
    }

    public function test_cancel_withdraws_release(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        $pass = $vehicle->fresh()->dealPass();
        app(CancelDeal::class)($deal->fresh(), $this->admin);
        $vehicle->refresh();
        $this->assertNotNull($pass->fresh()->revoked_at);
        $this->assertNull($vehicle->sold_at);
        $this->assertSame(0, $vehicle->requests()->where('type', RequestType::Release)->whereIn('state', \App\Park\RequestState::open())->count());
        $this->assertFalse($vehicle->releasesByQr());
    }

    public function test_expected_car_gets_release_on_intake(): void
    {
        [$offer, $deal, $vehicle, $yard] = $this->deal(VehicleState::Expected);
        $this->paid($offer, $deal);
        $vehicle->refresh();
        $this->assertNotNull($vehicle->dealPass());
        $this->assertSame(0, $vehicle->requests()->where('type', RequestType::Release)->count());
        $this->assertSame('Едет на парковку', Handover::for($deal->fresh())->where);

        $vehicle->update(['yard_id' => $yard->id, 'state' => VehicleState::Stored, 'accepted_at' => now()]);
        \App\Park\Events\VehicleAccepted::dispatch($vehicle->fresh(), null, $this->keeper);
        $this->assertSame($deal->id, $vehicle->fresh()->requests()->where('type', RequestType::Release)->first()?->deal_id);
    }

    /** Повторная сверка (следующий шаг, приём, тот же получатель) не гасит выданный QR. */
    public function test_repeated_sync_keeps_the_pass(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        $pass = $vehicle->fresh()->dealPass();
        app(\App\Offers\Actions\SyncParkRelease::class)($deal->fresh(), $this->admin);
        app(\App\Offers\Actions\SyncParkRelease::class)($deal->fresh(), $this->admin);
        $this->assertNull($pass->fresh()->revoked_at);
        $this->assertSame($pass->id, $vehicle->fresh()->dealPass()->id);
    }

    /** «Покупатель отказался» на парковке сверка не перебивает; новый пропуск — только выбором получателя. */
    public function test_parking_refusal_is_not_overridden(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        $this->paid($offer, $deal);
        app(\App\Park\Actions\RefuseRelease::class)($vehicle->fresh(), $this->keeper, 'Не приехал');
        app(\App\Offers\Actions\SyncParkRelease::class)($deal->fresh(), $this->admin);
        $this->assertNull($vehicle->fresh()->dealPass());
        $this->assertNull($vehicle->fresh()->sold_at);
        Notification::assertSentTo($this->manager, \App\Notifications\ParkPassRevokedNotice::class);

        app(\App\Offers\Actions\SetReceiver::class)($deal->fresh(), $this->manager, ['who' => 'me']);
        $this->assertNotNull($vehicle->fresh()->dealPass());
    }

    /** Продажу, вписанную парковкой руками (не наша), сделка не перетирает. */
    public function test_manual_parking_sale_is_kept(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        app(\App\Park\Actions\MarkSold::class)($vehicle, $this->keeper, now(), 'Пётр Чужой', '+79001234567');
        $this->paid($offer, $deal);
        $this->assertSame('Пётр Чужой', $vehicle->fresh()->pickup_name);
        $this->assertNull($vehicle->fresh()->dealPass());
    }

    /**
     * Машину ждём на парковке (заявка на приём) — она едет к нам: вывоза менеджеру не заводится, «Забрал» нет (13.11.2026,
     * владелец: «зачем задача на вывоз, если тачка у нас на стоянке»), сделку это не держит. Страховая не довезла — приём
     * отменяют на парковке, и машина снова «у владельца».
     */
    public function test_expected_car_does_not_block_closing(): void
    {
        [$offer, $deal] = $this->deal(VehicleState::Expected);
        app(\App\Offers\Actions\AssignDealPickup::class)($offer->fresh(), $deal->fresh(), 'manager', $this->admin);
        $this->paid($offer, $deal);
        $this->assertNull(\App\Logistics\Transport::openFor($offer->fresh()));
        $this->assertNull($deal->fresh()->closeBlocker());
        $h = Handover::for($deal->fresh());
        $this->assertFalse($h->canPick);
        $this->assertNull($h->name);
    }

    /** Выдали не по пропуску сделки (страховой, её покупателю) — машина не «у менеджера». */
    public function test_release_to_someone_else_is_not_ours(): void
    {
        [$offer, $deal, $vehicle] = $this->deal();
        app(Release::class)($vehicle->fresh(), $this->keeper, now());
        $this->assertNotSame(\App\Offers\CarPlace::Keeper, $offer->fresh()->car_place);
    }
}
