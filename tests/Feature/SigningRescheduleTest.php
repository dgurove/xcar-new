<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\DeclineSigningSlots;
use App\Offers\Actions\PickSigningTime;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Events\InsurerReplied;
use App\Offers\Jobs\SendSigningLetter;
use App\Offers\Listeners\OnInsurerReply;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Альфа: «на 13:00 занято, можем предложить на 14:00» (01.12.2026, владелец: «спросить менеджера; да — пишем записывайте на 14:00,
 * нет — предложите другое»). Письма уходят поставщику сами — ошибка молчалива и дорога: не то время или не тому.
 */
class SigningRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private int $account;

    private function deal(): Deal
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Europe/Moscow'));
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Армен Хачян', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '0760/046/14092/26', 'floor_price' => 900000, 'asking_price' => 1100000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, $this->stage($vendor, 'Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1150000), $admin, scheme: DealScheme::Insurer)->fresh();
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        // Ветка с Альфой — ответ уходит в неё.
        $this->letter($deal, 'Добрый день! ДКП подготовлен.', now()->subHour());
        app(EnterStage::class)($offer->fresh(), $this->stage($vendor, 'Время подписания'));

        return $deal->fresh();
    }

    private function stage(Vendor $vendor, string $name): Stage
    {
        return Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
    }

    private function letter(Deal $deal, string $text, Carbon $at): Message
    {
        $thread = Thread::firstOrCreate(['account_id' => $this->account, 'offer_id' => $deal->offer_id], ['subject' => $deal->offer->claim_ref, 'last_message_at' => $at]);

        return Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => $at, 'subject' => 'RE: '.$deal->offer->claim_ref, 'text_body' => $text]);
    }

    private function stageName(Deal $deal): string
    {
        return $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name;
    }

    /** Задание письма записи — отправить сейчас; что ушло. */
    private function sent(Deal $deal): Message
    {
        $job = Queue::pushed(SendSigningLetter::class)->last();
        $this->assertNotNull($job, 'письмо записи не поставлено');
        app()->call([$job, 'handle']);
        Queue::fake();

        return Message::where('direction', 'out')->latest('id')->firstOrFail();
    }

    public function test_busy_time_asks_manager_then_yes_books_and_no_asks_supplier(): void
    {
        $deal = $this->deal();
        app(PickSigningTime::class)($deal, $this->manager, '2026-12-03 13:00');
        $this->assertSame('Запись на подписание', $this->stageName($deal));
        $this->assertStringContainsString('03.12 в 13:00', $this->sent($deal)->text_body);

        // «На 13:00 занято, можем предложить на 14:00» — сам на «Время подписания» с 14:00 того же дня, разбора нет.
        Carbon::setTestNow(now()->addMinutes(20));
        $busy = $this->letter($deal, "Добрый день. На 13:00 занято, можем предложить на 14:00.\nС уважением, Фартушняк Дарья", now());
        OnInsurerReply::queue($deal->fresh(), $busy);
        InsurerReplied::dispatch($deal->fresh(), $busy);
        $this->assertSame('Время подписания', $this->stageName($deal));
        $this->assertSame(['2026-12-03 14:00'], $deal->fresh()->signing_slots);
        $this->assertFalse(ReplyReview::pending()->where('message_id', $busy->id)->exists());

        // «Не подходит» — «предложите другое время», уходит само.
        app(DeclineSigningSlots::class)($deal->fresh(), $this->manager);
        $this->assertSame('Запись на подписание', $this->stageName($deal));
        $letter = $this->sent($deal);
        $this->assertStringContainsString('03.12 в 14:00 покупателю не подходит', $letter->text_body);
        $this->assertSame('implementation@alfastrah.ru', $letter->addresses()->where('kind', 'to')->value('email'));

        // Снова другое время — менеджер «Подходит 15:00» — «просим записать … в 15:00».
        Carbon::setTestNow(now()->addMinutes(20));
        $again = $this->letter($deal, 'На 14:00 тоже занято, свободно 15:00', now());
        InsurerReplied::dispatch($deal->fresh(), $again);
        $this->assertSame('Время подписания', $this->stageName($deal));
        app(PickSigningTime::class)($deal->fresh(), $this->manager, '2026-12-03 15:00');
        $this->assertSame('Запись на подписание', $this->stageName($deal));
        $this->assertStringContainsString('03.12 в 15:00', $this->sent($deal)->text_body);
        $this->assertNull($deal->fresh()->signing_declined);
    }
}
