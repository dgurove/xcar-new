<?php

namespace Tests\Feature;

use App\Billing\Bank\Actions\LinkTransaction;
use App\Billing\Bank\Transaction;
use App\Billing\Invoice;
use App\Logistics\TransportState;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Disclosures;
use App\Offers\Events\InsurerReplied;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Users\Role;
use App\Users\User;
use App\Vendors\DealFormat;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Совкомбанк (30.11.2026, начальник: «бардак»; 42 сделки с деньгами стояли на «Подписанном договоре» нашим ходом, 13 — на оплате):
 * деньги пришли — ТС забрали и договор подписан, шаги проходят сами, договор ждёт файла ходом менеджера; контакт из письма —
 * менеджеру сам. Молчаливо и дорого: сделка просто стоит.
 */
class SovcomPaidTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    private User $admin;

    private User $manager;

    private function deal(string $vin): Deal
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin ??= User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager ??= User::create(['name' => 'Виталий Зайцев', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        if (! isset($this->vendor)) {
            $this->vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => DealFormat::Commission]);
            app(ApplyPreset::class)($this->vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        }
        $offer = Offer::create(['vendor_id' => $this->vendor->id, 'claim_ref' => substr($vin, -6).'/2026', 'vin' => $vin, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, $this->stage('Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000), $this->admin, 100000, scheme: DealScheme::Prime);
        Invoice::where('deal_id', $deal->id)->delete();

        return $deal->fresh();
    }

    private function stage(string $name): Stage
    {
        return Stage::where('workflow_id', $this->vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
    }

    private function money(Deal $deal, int $amount): void
    {
        app(LinkTransaction::class)(Transaction::create(['external_id' => uniqid(), 'account' => '1', 'booked_at' => now()->toDateString(), 'direction' => 'in', 'amount' => $amount,
            'counterparty' => 'ИП Зайцев', 'purpose' => 'Оплата ТС vin '.$deal->offer->vin, 'state' => Transaction::UNMATCHED]));
    }

    private function position(Deal $deal): Position
    {
        return Position::where('offer_id', $deal->offer_id)->where('track', Track::Sale)->with('stage')->firstOrFail();
    }

    public function test_money_means_picked_up_and_signed(): void
    {
        $deal = $this->deal('XTA21140064123451');
        app(EnterStage::class)($deal->offer->fresh(), $this->stage('Забрать автомобиль'));
        $this->assertSame('Забрать автомобиль', $this->position($deal)->stage->name);
        // Вывоз «менеджер сам», назначен — как у двух таких на проде.
        $t = app(\App\Logistics\Actions\OpenPickup::class)($deal->offer->fresh(), $this->admin);
        app(\App\Logistics\Actions\AssignExecutor::class)($t, \App\Logistics\Channel::Manager, $this->manager, $this->admin);
        $this->assertSame(TransportState::Assigned, $t->fresh()->state);

        // Деньги по договору (цена минус вознаграждение) — забрал, оплатил, оплата получена; договор ждёт файла ходом менеджера.
        $this->money($deal, 1100000);
        $position = $this->position($deal);
        $this->assertSame('Подписанный договор', $position->stage->name);
        $this->assertNotSame(WaitsFor::Us, $position->waits_for);
        $this->assertTrue(Requirement::where('deal_id', $deal->id)->where('stage_id', $position->stage_id)->whereNull('done_at')->exists());
        $t = \App\Logistics\Transport::where('car_id', $deal->offer->car_id)->latest('id')->first();
        $this->assertNotNull($t, "вывоз есть");
        $this->assertSame(TransportState::Delivered, $t->state);

        // Менеджер приложил договор — дальше оплата поставщику.
        $exit = $position->stage->exitsFor(Actor::Manager, $deal->fresh())->first();
        app(TakeExit::class)($deal->offer->fresh(), $exit, Actor::Manager, $this->manager);
        $this->assertSame('Оплата поставщику', $this->position($deal)->stage->name);
    }

    public function test_partial_money_waits_for_check(): void
    {
        $deal = $this->deal('XTA21140064123452');
        app(EnterStage::class)($deal->offer->fresh(), $this->stage('Оплата счёта'));
        $this->money($deal, 400000);
        $this->assertSame('Проверка оплаты', $this->position($deal)->stage->name);

        // Пришло остальное — «Проверка оплаты» сама.
        $this->money($deal, 700000);
        $this->assertSame('Подписанный договор', $this->position($deal)->stage->name);
    }

    public function test_quiet_move_of_paid_deal_catches_up(): void
    {
        $deal = $this->deal('XTA21140064123453');
        app(EnterStage::class)($deal->offer->fresh(), $this->stage('Подписанный договор'));
        $this->money($deal, 1100000);
        // Тихий перенос назад на «Оплату счёта» (как `deals:garage-commission` 28.11) — догоняет сам.
        app(EnterStage::class)($deal->offer->fresh(), $this->stage('Оплата счёта'), $this->admin, ['quiet' => true]);
        $this->assertSame('Подписанный договор', $this->position($deal)->stage->name);
    }

    public function test_contact_from_letter_goes_to_manager(): void
    {
        $deal = $this->deal('XTA21140064123454');
        app(EnterStage::class)($deal->offer->fresh(), $this->stage('Забрать автомобиль'));
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $deal->offer->claim_ref, 'offer_id' => $deal->offer_id, 'last_message_at' => now()]);
        $letter = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'avto@sovcombank.ru',
            'date_at' => now(), 'subject' => 'RE: '.$deal->offer->claim_ref, 'text_body' => "Добрый день!\nГотовы к передаче – 8-988-123-45-67 Иван.\nОригиналы документов пришлём почтой."]);
        ReplyReview::create(['message_id' => $letter->id, 'deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'state' => ReplyReview::PENDING]);
        InsurerReplied::dispatch($deal->fresh(), $letter);

        $deal = $deal->fresh();
        $this->assertSame('+7 988 123-45-67', str_replace("\u{00A0}", ' ', (string) Disclosures::latest(Disclosures::shown($deal), 'phone')));
        // Остальное письмо — сотрудникам: разбор висит.
        $this->assertTrue(ReplyReview::pending()->where('message_id', $letter->id)->exists());

        // Второе такое же письмо второй раз не показывается.
        InsurerReplied::dispatch($deal, $letter);
        $this->assertSame(1, Disclosures::shown($deal->fresh())->count());
    }
}
