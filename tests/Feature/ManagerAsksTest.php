<?php

namespace Tests\Feature;

use App\Chats\Actions\PostMessage;
use App\Chats\Chat;
use App\Chats\Message;
use App\Notifications\ChatNotice;
use App\Notifications\Notify;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\ManagerAsk;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\AttachChatFiles;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Дела менеджера там, где он смотрит (10.11.2026, владелец: «пишут в чат, а не кнопку жмут»; «Забрал» за менеджеров жали
 * админы): ход — и сообщением площадки в чате сделки с кнопками шага, ответ оттуда закрывает шаг, устаревшая кнопка не
 * отвечает на новый; «Ещё нет» прячет вопрос до завтра; реквизиты фотографией — ход наш. Ошибки молчаливые: кнопка в чате
 * ответила бы не на тот шаг, а «Ждут вас» и CRM разошлись бы в том, чей ход.
 */
class ManagerAsksTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    /** Сделка Альфы на «Согласии менеджера» — поставщик согласовал, ждём «Беру в работу». */
    private function deal(): array
    {
        Storage::fake('private');
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис Трофимов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'chat_enabled' => true])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000), $this->admin, 50000,
            scheme: DealScheme::forOffer($offer->fresh()), ownerPrice: 900000);
        $this->supplierTold($offer);
        $this->exit($offer, 'Поставщик согласовал');
        $this->assertSame('Согласие менеджера', $offer->fresh()->stage()->name);

        return [$offer->fresh(), $offer->fresh()->deal()->first()];
    }

    private function exit(Offer $offer, string $label): void
    {
        $o = $offer->fresh();
        $deal = $o->deal()->first();
        $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label && $e->fits($deal));
        $this->assertNotNull($exit, 'на «'.$o->stage()->name.'» нет «'.$label.'»');
        app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
    }

    public function test_step_message_in_chat_answers_from_chat_and_stale_key_does_nothing(): void
    {
        [$offer, $deal] = $this->deal();
        $requirement = $deal->openRequirement()->firstOrFail();
        $message = Message::where('requirement_id', $requirement->id)->first();
        $this->assertNotNull($message, 'ход менеджера — сообщением с кнопками в чате сделки');
        // «Привет, берём в работу?» и строкой ниже машина с VIN (15.11.2026).
        $this->assertStringStartsWith(Notify::CONSENT_ASK."\n".$offer->titleWithYear(), $message->text);
        $this->assertSame(1, Message::where('requirement_id', $requirement->id)->count());
        // Вопрос «Берём?» — и уведомлением чата, как с 06.11.2026.
        Notification::assertSentTo($this->manager, ChatNotice::class, fn ($n) => str_starts_with($n->message()->text, Notify::CONSENT_ASK));

        $chat = $message->chat;
        $this->actingAs($this->manager)->get("http://xcar.localhost/chats/{$chat->id}/messages?after=0")->assertOk()
            ->assertSee('name="requirement" value="'.$requirement->id.'"', false)->assertSee('Беру в работу');

        $take = $requirement->stage->exits->first(fn ($e) => $e->takes());
        $this->actingAs($this->manager)->post("http://xcar.localhost/deals/{$deal->id}/reply", ['exit' => $take->id, 'requirement' => $requirement->id, 'back' => "/chats/{$chat->id}"])
            // Согласие — сразу на сделку с окном «Кто покупатель?» (10.11.2026, `AskBuyer`), а не обратно в чат.
            ->assertRedirect($deal->fresh()->href())->assertSessionHas('open_sheet', 'deal-buyer-ask-'.$deal->id);
        $this->assertNotNull($requirement->fresh()->done_at);
        $this->assertSame('Подтверждение покупки', $offer->fresh()->stage()->name);
        // Под сообщением — ни кнопок, ни строки: ответ — сообщением менеджера с цитатой вопроса (03.12.2026, `StepAsk::answer`).
        $this->actingAs($this->manager)->get("http://xcar.localhost/chats/{$chat->id}/messages/{$message->seq}")->assertOk()
            ->assertDontSee('name="requirement"', false)->assertDontSee('msg-step-done', false);
        $reply = Message::where('chat_id', $chat->id)->where('ask', 'answer')->where('reply_to', $message->seq)->first();
        $this->assertNotNull($reply, 'ответ кнопкой — сообщением');
        $this->assertSame($this->manager->id, $reply->author_id);
        $this->assertSame($take->label, $reply->text);
        // Пуша о нём нет: о согласии свои уведомления сделки.
        Notification::assertNotSentTo(\App\Users\User::withRole(\App\Users\Role::Admin)->get(), ChatNotice::class, fn ($n) => $n->message()->id === $reply->id);

        // Старая кнопка (вкладка не обновилась) на новый шаг не отвечает.
        $this->actingAs($this->manager)->post("http://xcar.localhost/deals/{$deal->id}/reply", ['exit' => $take->id, 'requirement' => $requirement->id])
            ->assertSessionHas('toast', 'Ответ уже не нужен');
        $this->assertSame('Подтверждение покупки', $offer->fresh()->stage()->name);
    }

    public function test_later_hides_question_until_tomorrow(): void
    {
        [, $deal] = $this->deal();
        $ask = ManagerAsk::for($deal->fresh());
        $this->assertTrue($ask->taps());
        $this->actingAs($this->manager)->post("http://xcar.localhost/deals/{$deal->id}/later")->assertRedirect();
        $this->assertTrue($deal->openRequirement()->first()->prompted_at->isToday());
    }

    /**
     * Покупатель — поля заполняет менеджер (13.11.2026, владелец: «"внесём сами" не катит»): плитка «ИП» заводит покупателя вида
     * ИП, ставит в договор и открывает «Данные для договора»; дело остаётся у менеджера, пока поля и скан не внесены; имя
     * аккаунта — из полей.
     */
    public function test_buyer_kind_tile_opens_fields_and_keeps_task_with_manager(): void
    {
        [$offer, $deal] = $this->deal();
        $this->exit($offer, 'Беру в работу');
        $this->exit($offer, 'Поставщик просит реквизиты');
        // С 18.11.2026 (1e0877a1) — сразу «Письмо с реквизитами»: покупатель — в самом шаге, шага «Нет реквизитов» нет.
        $this->assertSame('Письмо с реквизитами', $offer->fresh()->stage()->name);

        // Плитка человека не заводит (21.11.2026): черновик данных у договора, передумал вид — тот же черновик.
        $buyers = User::count();
        $this->actingAs($this->manager)->post("http://xcar.localhost/deals/{$deal->id}/buyer-new", ['kind' => 'company'])->assertRedirect();
        $this->actingAs($this->manager)->post("http://xcar.localhost/deals/{$deal->id}/buyer-new", ['kind' => 'ip'])
            ->assertRedirect()->assertSessionHas('open_sheet', 'deal-buyer-new');
        $this->assertSame($buyers, User::count(), 'покупателя до сохранения нет');
        $deal = $deal->fresh();
        $contract = DealContract::for($deal);
        $this->assertNull($contract->buyer_user_id);
        $this->assertSame(\App\Billing\PartyKind::Entrepreneur, $contract->draftParty->kind);
        $this->assertNotNull($deal->managerTask(), 'заполнить — дело менеджера');
        $this->actingAs($this->manager)->get("http://xcar.localhost/deals/{$deal->id}")->assertOk()->assertSee('ОГРНИП')->assertSee('не сохранён');

        // Скан паспорта — к черновику: человека ещё нет, а грузить можно.
        \Illuminate\Support\Facades\Queue::fake();
        $this->actingAs($this->manager)->post("http://xcar.localhost/parties/{$contract->draft_party_id}/passport/main",
            ['file' => \Illuminate\Http\UploadedFile::fake()->image('main.jpg', 400, 300)], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotNull($contract->draftParty->fresh()->passportScan('main'));

        // Ошибка в полях — покупателя всё ещё нет.
        $this->actingAs($this->manager)->put("http://xcar.localhost/deals/{$deal->id}/contract", ['buyer_id' => 'draft', 'buyer' => ['kind' => 'ip', 'name' => 'Рысьева Анна Игоревна']])
            ->assertSessionHasErrors('buyer.inn');
        $this->assertSame($buyers, User::count());

        $this->actingAs($this->manager)->put("http://xcar.localhost/deals/{$deal->id}/contract", ['buyer_id' => 'draft', 'buyer' => ['kind' => 'ip',
            'name' => 'Рысьева Анна Игоревна', 'inn' => '781234567890', 'ogrn' => '312784700012345', 'legal_address' => 'Санкт-Петербург',
            'account' => '40802810000000000001', 'bank_name' => 'Точка', 'bik' => '044525104']])->assertRedirect()->assertSessionHas('toast', 'Покупатель добавлен');
        $contract = DealContract::for($deal->fresh());
        $buyer = $contract->buyer;
        $this->assertNotNull($buyer, 'покупатель встал в сделку');
        $this->assertNull($contract->draft_party_id);
        $this->assertSame('Анна Рысьева', $buyer->name);
        $this->assertSame($this->manager->id, $buyer->manager_id);
        $this->assertTrue($buyer->isBuyer());
        $this->assertSame('781234567890', $buyer->party->inn);
        $this->assertSame(0, User::where('name', \App\Users\Actions\AddPerson::UNNAMED)->count());
    }

    public function test_chat_photo_goes_into_step_files_and_stays_in_chat(): void
    {
        [$offer, $deal] = $this->deal();
        $chat = Chat::where('offer_id', $offer->id)->where('user_id', $this->manager->id)->firstOrFail();
        $message = app(PostMessage::class)($chat, $this->manager, 'чек', [UploadedFile::fake()->image('check.jpg', 600, 800)]);
        $requirement = Requirement::where('deal_id', $deal->id)->whereNull('done_at')->firstOrFail();

        $this->assertSame(1, app(AttachChatFiles::class)($requirement, $message->load('files')));
        $this->assertCount(1, $requirement->fresh()->getMedia('files'));
        Storage::disk('private')->assertExists($message->files->first()->path);
    }
}
