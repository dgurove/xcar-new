<?php

namespace Tests\Feature;

use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PostMessage;
use App\Chats\Chat;
use App\Chats\File;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Файл чата сделки — в сделку (10.12.2026, `Chats\Actions\FileToDeal`): доступ (чужой менеджер, чужой файл), паспорт без
 * покупателя — в черновик, договор, платёжка без ожидания оплаты — отказ словами. Ошибка молчалива: паспорт клиента лёг бы не в ту
 * сделку или менеджер разложил бы чужой файл.
 */
class ChatFileToDealTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    /** @return array{0: Deal, 1: Chat} */
    private function deal(): array
    {
        Storage::fake('private');
        Notification::fake();
        Queue::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Евгений Тужиков', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000), $this->admin, 50000,
            scheme: DealScheme::forOffer($offer->fresh()), ownerPrice: 900000);

        return [$deal->fresh(), app(OpenChat::class)($offer->fresh(), $this->manager, greet: false)];
    }

    /** Снимки разного размера: одинаковые по байтам — один и тот же файл (`PhotoIngest` узнаёт двойника по отпечатку). */
    private function photo(string $name): UploadedFile
    {
        static $n = 0;

        return UploadedFile::fake()->image($name, 600 + ++$n * 10, 800);
    }

    public function test_manager_sends_passport_into_deal_draft(): void
    {
        [$deal, $chat] = $this->deal();
        $r = $this->actingAs($this->manager)->post(Surface::Site->url('/chats/'.$chat->id.'/messages'),
            ['text' => '', 'files' => [$this->photo('p1.jpg'), $this->photo('p2.jpg')], 'as' => 'passport'])->assertOk();
        // Сообщение — сразу, в сделку — вторым запросом по `X-Chat-Deal` (12.12.2026).
        $message = $chat->messages()->latest('id')->first();
        $this->assertSame((string) $message->seq, $r->headers->get('X-Chat-Deal'));
        $this->assertSame('Паспорт', $message->text);
        $this->assertNull($message->files()->value('deal_as'));
        $done = $this->actingAs($this->manager)->postJson(Surface::Site->url('/chats/'.$chat->id.'/messages/'.$message->seq.'/deal'), ['as' => 'passport'])
            ->assertOk()->assertJsonPath('toast', 'Паспорт в сделке');
        $this->assertStringContainsString('buyer=new', (string) $done->json('open'));
        $this->assertSame(['passport', 'passport'], $message->files()->orderBy('id')->pluck('deal_as')->all());
        $draft = DealContract::for($deal)->fresh()->draftParty;
        $this->assertNotNull($draft);
        $this->assertSame(['main', 'reg'], $draft->getMedia('passport')->map(fn ($m) => $m->getCustomProperty('page'))->sort()->values()->all());
    }

    public function test_only_own_files_and_own_deal(): void
    {
        [$deal, $chat] = $this->deal();
        $staffMessage = app(PostMessage::class)($chat, $this->admin, 'Счёт', [$this->photo('schet.jpg')]);
        $own = app(PostMessage::class)($chat, $this->manager, 'Фото', [$this->photo('pasp.jpg')]);
        $stranger = User::create(['name' => 'Чужой', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $url = fn ($m) => Surface::Site->url('/chats/'.$chat->id.'/files/'.$m->files()->first()->id.'/deal');

        $this->actingAs($stranger)->postJson($url($own), ['as' => 'passport'])->assertNotFound();
        $this->actingAs($this->manager)->postJson($url($staffMessage), ['as' => 'passport'])->assertNotFound();
        $this->actingAs($this->manager)->postJson($url($own), ['as' => 'nonsense'])->assertNotFound();
        $this->assertNull(File::where('message_id', $own->id)->value('deal_as'));
    }

    public function test_staff_files_contract_and_payment_is_refused_off_pay_step(): void
    {
        [$deal, $chat] = $this->deal();
        $message = app(PostMessage::class)($chat, $this->manager, 'Договор', [$this->photo('dkp1.jpg'), $this->photo('dkp2.jpg')]);
        $file = $message->files()->orderBy('id')->first();
        $url = Surface::Crm->url('/chats/'.$chat->id.'/files/'.$file->id.'/deal');

        $this->actingAs($this->admin)->postJson($url, ['as' => 'payment'])->assertStatus(422)->assertJsonPath('message', 'Сейчас оплату не ждём: документ об оплате прикладывают на шаге оплаты');
        $this->assertNull($file->fresh()->deal_as);

        $this->actingAs($this->admin)->postJson($url, ['as' => 'contract'])->assertOk()->assertJsonPath('toast', 'Договор в сделке');
        // Страницы договора — все файлы сообщения одним документом.
        $this->assertSame(['contract', 'contract'], $message->files()->orderBy('id')->pluck('deal_as')->all());
        $this->assertCount(1, $deal->fresh()->getMedia('signed_contract'));
        $this->actingAs($this->admin)->postJson($url, ['as' => 'contract'])->assertOk()->assertJsonPath('toast', 'Уже в сделке');
        $this->assertCount(1, $deal->fresh()->getMedia('signed_contract'));
    }
}
