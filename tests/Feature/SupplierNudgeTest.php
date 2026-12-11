<?php

namespace Tests\Feature;

use App\Http\Middleware\TouchSeen;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\InterestLetter;
use App\Offers\Listeners\MarkSupplierLetter;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SupplierNudge;
use App\Offers\SupplierNudgeLog;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actor;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Напоминания поставщику (30.11.2026, `Offers\SupplierNudge`): письмо шага ушло, ответа нет — по рабочим дням в 12:00 одно письмо
 * «Просьба подтвердить оплату» ответом в его ветку; второй раз за день — нет; поставщик ответил — нет. Ошибка здесь молчалива и
 * дорога: поставщику ушла бы пачка писем.
 */
class SupplierNudgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_nudge_once_a_day_until_supplier_answers(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        Carbon::setTestNow(Carbon::parse('2026-12-01 11:00', 'Europe/Moscow'));
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование напоминания']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00999/26', 'floor_price' => 900000, 'asking_price' => 1100000,
            'bids_close_at' => now()->addDay(), 'contact_email' => 'claims@alfa.test']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1150000), $admin, scheme: DealScheme::Insurer);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', 'Подтверждение оплаты')->firstOrFail());

        // Документ об оплате ушёл вчера — шаг ждёт поставщика.
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()->subDay()]);
        $sent = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'message_id' => '<pay@xcar.ru>',
            'date_at' => now()->subDay(), 'subject' => $offer->claim_ref, 'text_body' => 'Документ об оплате во вложении']);
        $position = $offer->fresh()->position(Track::Sale);
        $position->update(['waits_for' => null, 'payload' => [...($position->payload ?? []), 'letter_id' => $sent->id, 'letter_at' => $sent->date_at->toIso8601String()]]);
        $this->assertSame(WaitsFor::Supplier, $position->fresh()->waitsFor());

        $ours = fn () => Message::where('thread_id', $thread->id)->where('direction', 'out')->whereKeyNot($sent->id)->get();
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(1, $ours());
        $this->assertStringContainsString('Просьба подтвердить оплату', strip_tags((string) $ours()->first()->html_body));
        $this->assertStringContainsString('claims@alfa.test', (string) $ours()->first()->addresses->pluck('email')->implode(','));

        // Второй прогон в тот же день — второго письма нет.
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(1, $ours());

        // Назавтра — снова.
        Carbon::setTestNow(now()->addDay());
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(2, $ours());

        // Поставщик ответил — больше не напоминаем, напоминания до ответа отмечены отвеченными (статистика настроек).
        Carbon::setTestNow(now()->addDay());
        $reply = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'claims@alfa.test',
            'message_id' => '<ans@alfa.test>', 'date_at' => now(), 'subject' => 'RE: '.$offer->claim_ref, 'text_body' => 'Оплата поступила']);
        SupplierNudge::answered($offer->fresh(), $reply->fresh());
        $this->assertSame(2, SupplierNudgeLog::where('offer_id', $offer->id)->whereNotNull('answered_at')->count());
        $position = $position->fresh();
        $position->update(['payload' => [...$position->payload, 'reply_at' => now()->toIso8601String()], 'waits_for' => WaitsFor::Us]);
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(2, $ours());

        // Шаг снова «ждём поставщика», а его ответ лежит после нашего письма (11.12.2026, Prado 8392/046/02875/26: «Реквизиты уже
        // отправлены» засчитали письмо позже пришедшего счёта) — не напоминаем.
        Carbon::setTestNow(now()->addDay());
        $position = $position->fresh();
        $position->update(['payload' => array_diff_key($position->payload, ['reply_at' => 1]), 'waits_for' => null]);
        $this->assertSame('ответили '.$reply->date_at->format('d.m'), SupplierNudge::wait($position->fresh()->setRelation('offer', $offer->fresh()), 'payment'));
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(2, $ours());

        // Ответ разобран «Ответ не нужен» — ждём его и дальше напоминаем.
        $position = $position->fresh();
        $position->update(['payload' => [...$position->payload, 'reply_at' => $reply->date_at->toIso8601String()], 'waits_for' => WaitsFor::Us]);
        $this->assertTrue($position->fresh()->replyHandled());
        Carbon::setTestNow(now()->addDay());
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(3, $ours());
        Carbon::setTestNow();
    }

    /**
     * Письмо о покупке — один раз на машину (07.12.2026, начальник: второе «Выражаем интерес» Альфа читает как подтверждение):
     * «Дублирую» нет ни само, ни кнопкой; второе письмо шаблоном или теми же словами не уходит; шаг при новом входе засчитывает
     * ушедшее, даже если разговор с поставщиком «рвался».
     */
    public function test_purchase_letter_only_once(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        Carbon::setTestNow(Carbon::parse('2026-12-01 11:00', 'Europe/Moscow'));
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000011', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000012', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование дубль']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00777/26', 'floor_price' => 700000, 'asking_price' => 900000,
            'bids_close_at' => now()->addDay(), 'contact_email' => 'claims@alfa.test']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 950000), $admin, scheme: DealScheme::Insurer);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', 'Письмо о покупке')->firstOrFail());

        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()->subDays(29)]);
        $step = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'from_name' => 'XCAR',
            'message_id' => '<buy@xcar.ru>', 'date_at' => now()->subDays(29), 'subject' => $offer->claim_ref,
            'text_body' => "Здравствуйте!\n\nВыражаем интерес в покупке Kia Rio за 700 000 ₽\n\nС уважением,\nАндрей Кузнецов"]);
        $position = $offer->fresh()->position(Track::Sale);
        $position->update(['waits_for' => null, 'payload' => [...($position->payload ?? []), 'letter_id' => $step->id, 'letter_at' => $step->date_at->toIso8601String()]]);
        $ours = fn () => Message::where('thread_id', $thread->id)->where('direction', 'out')->whereKeyNot($step->id)->get();

        // Само «Дублирую» не уходит (кнопки нет: с 08.12.2026 «Напомнить поставщику» — окно письма).
        foreach ([30, 60] as $days) {
            Carbon::setTestNow(Carbon::parse('2026-12-01 11:00', 'Europe/Moscow')->addDays($days));
            $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        }
        $this->assertCount(0, $ours());
        $this->assertSame($step->id, InterestLetter::sent($offer)?->id);

        // Второе письмо шаблоном или теми же словами — ошибка, не уходит; другое письмо — уходит.
        $template = InterestLetter::templateId();
        $send = fn (array $form) => $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', $form + ['account' => 'deal', 'to' => 'claims@alfa.test',
            'subject' => $offer->claim_ref, 'offer' => $offer->id]);
        $send(['body' => '<div>Здравствуйте!</div><div>Подтверждаем актуальность</div>', 'template' => $template])->assertSessionHasErrors('body');
        $send(['body' => '<div>Здравствуйте!</div><div><br></div><div>Выражаем интерес в покупке Kia Rio за 650 000 ₽</div>'])->assertSessionHasErrors('body');
        $this->assertCount(0, $ours());
        $send(['body' => '<div>Здравствуйте! Просьба прислать ПТС.</div>'])->assertSessionHasNoErrors();
        $this->assertSame(1, Message::where('direction', 'out')->whereKeyNot($step->id)->count());

        // Шаг снова (другой менеджер, разговор «рвался» переоценкой) — письмо засчитано.
        $stage = Stage::where('workflow_id', $workflow)->where('name', 'Письмо о покупке')->firstOrFail();
        $offer->log(OfferEventType::Reprice, $admin, []);
        $this->assertSame($step->id, MarkSupplierLetter::already($offer->fresh(), $stage)?->id);
        Carbon::setTestNow();
    }

    /**
     * Переписка с поставщиком была до сделки — письмо о покупке не нужно (07.12.2026, Z691/046/18227/25: мы просили фото и ПТС, договорились
     * об осмотре, а после «Принять» ушло «Выражаем интерес… за 419 000 ₽», и Альфа выставила счёт): шаг ждёт не письма, а «Спросить
     * менеджера», письмо о покупке не уходит.
     */
    public function test_purchase_letter_not_needed_after_talk(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000021', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000022', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование переписка']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'Z691/046/18227/25', 'floor_price' => 419000, 'asking_price' => 680000,
            'bids_close_at' => now()->addDay(), 'contact_email' => 'claims@alfa.test']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()->subDays(8)]);
        $talk = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'from_name' => 'XCAR',
            'message_id' => '<talk@xcar.ru>', 'date_at' => now()->subDays(8), 'sent_at' => now()->subDays(8), 'subject' => $offer->claim_ref,
            'text_body' => "Здравствуйте!\n\nПо убытку Z691/046/18227/25 пришлите, пожалуйста: фото ТС, ПТС, регион."]);
        $talk->addresses()->create(['kind' => 'to', 'email' => 'claims@alfa.test', 'position' => 0]);
        // Пересылка коллеге раньше — не переписка с поставщиком.
        $forward = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'from_name' => 'XCAR',
            'message_id' => '<fwd@xcar.ru>', 'date_at' => now()->subDays(9), 'sent_at' => now()->subDays(9), 'subject' => 'Fwd: '.$offer->claim_ref,
            'text_body' => 'Посмотри машину']);
        $forward->addresses()->create(['kind' => 'to', 'email' => 'colleague@gmail.test', 'position' => 0]);

        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 650000), $admin, scheme: DealScheme::Insurer);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', 'Письмо о покупке')->firstOrFail(), $admin);

        $position = $offer->fresh()->position(Track::Sale);
        $this->assertSame('talked', $position->letterStatus());
        $this->assertSame($talk->id, $position->payload['letter_skip']['id']);
        $this->assertSame(WaitsFor::Us, $position->waitsFor());
        $this->assertSame('ask-consent', $position->todo()['key'] ?? null);

        // Письмо о покупке не уходит ни шаблоном, ни словами.
        $send = fn (array $form) => $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', $form + ['account' => 'deal', 'to' => 'claims@alfa.test',
            'subject' => $offer->claim_ref, 'offer' => $offer->id]);
        $send(['body' => '<div>Выражаем интерес в покупке за 419 000 ₽</div>', 'template' => InterestLetter::templateId()])->assertSessionHasErrors('body');
        $this->assertSame(2, Message::where('direction', 'out')->count());
        $this->assertNull($position->deadline_at);

        // «Спросить менеджера» — дальше «Согласие менеджера»; письмо о покупке и там не уходит.
        $ask = $position->stage->exitsFor(Actor::Staff, $offer->fresh()->deal)->first(fn ($x) => $x->to?->asksConsent());
        $this->withoutMiddleware(TouchSeen::class)->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->fresh()->number.'/exit/'.$ask->id)->assertRedirect();
        $this->assertSame('Согласие менеджера', $offer->fresh()->position(Track::Sale)->stage->name);
        $send(['body' => '<div>Здравствуйте!</div><div>Выражаем интерес в покупке за 419 000 ₽</div>'])->assertSessionHasErrors('body');
        $this->assertSame(2, Message::where('direction', 'out')->count());
    }

    /** Переписка только с коллегой (пересылка) — письмо о покупке нужно, шаг просит его, как обычно. */
    public function test_forward_is_not_supplier_talk(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000031', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000032', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование пересылка']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'Z691/046/18228/25', 'floor_price' => 419000, 'asking_price' => 680000,
            'bids_close_at' => now()->addDay(), 'contact_email' => 'claims@alfa.test']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()->subDays(8)]);
        $forward = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'from_name' => 'XCAR',
            'message_id' => '<fwd2@xcar.ru>', 'date_at' => now()->subDays(8), 'sent_at' => now()->subDays(8), 'subject' => 'Fwd: '.$offer->claim_ref, 'text_body' => 'Посмотри']);
        $forward->addresses()->create(['kind' => 'to', 'email' => $manager->email ?? 'manager@xcar.ru', 'position' => 0]);

        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 650000), $admin, scheme: DealScheme::Insurer);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', 'Письмо о покупке')->firstOrFail(), $admin);

        $this->assertSame('unsent', $offer->fresh()->position(Track::Sale)->letterStatus());
        $this->assertNull(InterestLetter::blockError($offer->fresh()));
    }
}
