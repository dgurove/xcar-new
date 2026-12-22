<?php

namespace Tests\Feature;

use App\Billing\Acquiring\PayerKind;
use App\Billing\Acquiring\PayLink;
use App\Billing\Acquiring\PayLinkState;
use App\Billing\Actions\RecordPayment;
use App\Billing\Actions\StorePassportScan;
use App\Billing\Events\PaidOnline;
use App\Billing\InvoiceState;
use App\Billing\PaymentSource;
use App\Chats\Actions\OpenChat;
use App\Chats\Actions\PlatformMessage;
use App\Chats\Message;
use App\Chats\Needs;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Support\Money;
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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Просьба менеджеру в чате закрывается, когда её сделали (11.12.2026, владелец по чату Армена: «Нужно заполнить покупателя»
 * висело, хотя покупателя уже заполнили за менеджера). Сделал сотрудник — ответ площадки с цитатой, сам менеджер — без ответа.
 * Тихая ошибка: менеджера путает старая просьба.
 */
class ChatNeedsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private function deal(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Армен Хачян', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());

        return app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime)->fresh();
    }

    private function save(Deal $deal, User $by): void
    {
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => null], 'buyer' => ['kind' => 'person',
            'name' => 'Аракелян Валерий Иванович', 'birth_at' => '1999-09-07', 'passport' => '4519 391936', 'passport_issued' => 'ГУ МВД',
            'passport_issued_at' => '2019-10-01', 'reg_address' => 'г. Москва']], $by);
    }

    private function ask(Deal $deal): Message
    {
        return Needs::ask(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), Needs::BUYER, 'Поставщик просит реквизиты для счёта. Нужно заполнить покупателя в сделке');
    }

    /** Скан паспорта покупателя — разворот и прописка (без них покупатель не готов: `Deal::buyerGap`). */
    private function scans(Deal $deal, User $by): void
    {
        $party = DealContract::for($deal->fresh())->buyer->party;
        app(StorePassportScan::class)($party, 'main', [UploadedFile::fake()->image('main.jpg', 800, 600), UploadedFile::fake()->image('reg.jpg', 640, 480)], $by);
    }

    private function replies(Message $ask)
    {
        return Message::where('chat_id', $ask->chat_id)->where('seq', '>', $ask->seq)->where('text', 'like', 'Покупателя заполнили сами%');
    }

    public function test_staff_completing_the_buyer_answers_the_ask(): void
    {
        $deal = $this->deal();
        $ask = $this->ask($deal);

        // Менеджер внёс данные, а скана нет — покупатель ещё не готов, просьба открыта.
        $this->save($deal, $this->manager);
        $this->assertNull($ask->fresh()->need_done_at);

        // Скан приложил сотрудник — просьба закрыта, площадка отвечает цитатой.
        $this->scans($deal, $this->admin);
        $this->assertNotNull($ask->fresh()->need_done_at);
        $reply = $this->replies($ask)->sole();
        $this->assertSame($ask->seq, $reply->reply_to);
        // Реквизиты целиком и сканы, а не одно имя (12.12.2026: «Марина Минакова ни о чём не говорит»).
        $this->assertStringContainsString('Аракелян Валерий Иванович', $reply->text);
        $this->assertStringContainsString('Паспорт: 4519 391936', $reply->text);
        $this->assertSame(2, $reply->files()->count());

        // Сохранили ещё раз — второго ответа нет.
        $this->save($deal, $this->admin);
        $this->assertSame(1, $this->replies($ask)->count());
    }

    public function test_manager_completing_himself_answers_with_the_buyer_card(): void
    {
        $deal = $this->deal();
        $ask = $this->ask($deal);

        $this->save($deal, $this->manager);
        $this->scans($deal, $this->manager);

        // Его сообщением ответом на просьбу: ФИО, паспорт, сканы; площадка не отвечает.
        $this->assertNotNull($ask->fresh()->need_done_at);
        $this->assertSame(0, $this->replies($ask)->count());
        $own = Message::where('chat_id', $ask->chat_id)->where('author_id', $this->manager->id)->where('text', 'like', 'Заполнил покупателя%')->sole();
        $this->assertSame($ask->seq, $own->reply_to);
        $this->assertStringContainsString('Паспорт: 4519 391936', $own->text);
        $this->assertSame(2, $own->files()->count());
        $this->assertSame(0, Message::where('chat_id', $ask->chat_id)->where('text', 'like', 'Покупатель: %')->count());

        // Сохранил ещё раз — второй карточки нет.
        $this->travel(5)->minutes();
        $this->save($deal, $this->manager);
        $this->assertSame(1, Message::where('chat_id', $ask->chat_id)->where('text', 'like', 'Заполнил покупателя%')->count());
    }

    public function test_without_an_ask_nothing_is_said(): void
    {
        $deal = $this->deal();

        $this->save($deal, $this->admin);
        $this->scans($deal, $this->admin);

        $this->assertSame(0, Message::where('text', 'like', 'Покупателя заполнили сами%')->count());
    }

    public function test_paid_invoices_answer_the_pay_ask(): void
    {
        $deal = $this->deal();
        $this->save($deal, $this->manager);
        $ask = Needs::ask(app(OpenChat::class)($deal->offer, $deal->buyer, greet: false), Needs::PAY, 'Просим оплатить');
        $open = $deal->fresh()->issuedInvoices()->where('state', InvoiceState::Issued)->get();
        $this->assertNotEmpty($open);

        foreach ($open as $invoice) {
            app(RecordPayment::class)($invoice->fresh(), $this->admin, (float) $invoice->fresh()->remaining());
        }

        $this->assertNotNull($ask->fresh()->need_done_at);
        $this->assertSame(1, Message::where('chat_id', $ask->chat_id)->where('reply_to', $ask->seq)->where('text', 'like', 'Оплата получена:%')->count());
    }

    /** Оплата по ссылке — всегда сообщением с суммой, цитатой ссылки, и одним (22.12.2026: 403 000 ₽ пришли, а в чате тишина). */
    public function test_payment_by_link_is_always_told_once(): void
    {
        $deal = $this->deal();
        $this->save($deal, $this->manager);
        $invoice = $deal->fresh()->issuedInvoices()->where('state', InvoiceState::Issued)->firstOrFail();
        $link = $invoice->openLink() ?? PayLink::create(['code' => PayLink::freshCode(), 'invoice_id' => $invoice->id,
            'amount' => $invoice->total, 'payer_kind' => PayerKind::Self, 'state' => PayLinkState::Open, 'created_by' => $this->admin->id]);
        $chat = app(OpenChat::class)($deal->offer, $deal->buyer, greet: false);
        $sent = app(PlatformMessage::class)($chat, 'Ссылка на оплату: '.$link->url());

        $amount = (float) $invoice->remaining();
        $payment = app(RecordPayment::class)($invoice->fresh(), $this->admin, $amount, source: PaymentSource::Acquiring);
        PaidOnline::dispatch($link->fresh(), $payment);

        $told = Message::where('chat_id', $chat->id)->where('text', 'like', '%плата%получена%')->get();
        $this->assertCount(1, $told);
        $this->assertSame('Оплата по ссылке на '.Money::rub($amount).' получена', $told[0]->text);
        $this->assertSame($sent->seq, $told[0]->reply_to);
    }
}
