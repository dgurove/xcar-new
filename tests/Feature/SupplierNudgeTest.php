<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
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

        // Поставщик ответил — больше не напоминаем.
        Carbon::setTestNow(now()->addDay());
        $position = $position->fresh();
        $position->update(['payload' => [...$position->payload, 'reply_at' => now()->toIso8601String()], 'waits_for' => WaitsFor::Us]);
        $this->artisan('offers:nudge-suppliers')->assertSuccessful();
        $this->assertCount(2, $ours());
        Carbon::setTestNow();
    }
}
