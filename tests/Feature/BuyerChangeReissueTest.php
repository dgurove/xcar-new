<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\SyncSupplierStep;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * «Поменялся покупатель» после счёта поставщика (13.12.2026, владелец по Prado 8392/046/02875/26): шаг не откатывается, а идёт вперёд —
 * «Новые реквизиты», письмо «перевыставить счёт», прежний счёт шаг не проходит, новый — проходит; после оплаты поставщику — отказ.
 */
class BuyerChangeReissueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private int $account;

    private Thread $thread;

    private function deal(string $stage): Deal
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование 8392']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '8392/046/02875/26', 'floor_price' => 900000, 'asking_price' => 1100000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1150000), $this->admin, scheme: DealScheme::Insurer)->fresh();
        $this->buyer($deal, 'Максим Нефёдов');
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $this->thread = Thread::create(['account_id' => $this->account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()]);
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', $stage)->firstOrFail());

        return $deal->fresh();
    }

    /** Покупатель менеджера — выбором в CRM (`SaveDealContract`), как «Из покупателей менеджера». */
    private function buyer(Deal $deal, string $name): void
    {
        $buyer = User::create(['name' => $name, 'phone' => '7900'.random_int(1000000, 9999999), 'roles' => [Role::Buyer], 'manager_id' => $this->manager->id, 'approved_at' => now()]);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => $buyer->id], $this->admin);
    }

    private function ours(string $text): Message
    {
        $this->travel(5)->minutes();

        return Message::create(['account_id' => $this->account, 'thread_id' => $this->thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'send_state' => 'sent', 'date_at' => now(), 'sent_at' => now(), 'subject' => 'RE: 8392/046/02875/26', 'text_body' => $text]);
    }

    private function invoice(): Message
    {
        $this->travel(5)->minutes();
        $bill = Message::create(['account_id' => $this->account, 'thread_id' => $this->thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now(), 'subject' => 'RE: 8392/046/02875/26', 'text_body' => "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!!"]);
        DB::table('mail_attachments')->insert(['message_id' => $bill->id, 'filename' => now()->format('YmdHis').'.pdf', 'mime' => 'application/pdf', 'size' => 1000,
            'is_inline' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $bill;
    }

    private function stage(Deal $deal): string
    {
        return $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name;
    }

    public function test_change_after_invoice_goes_forward_and_new_invoice_passes(): void
    {
        $deal = $this->deal('Письмо с реквизитами');
        $this->ours('Добрый день, паспорт для счета во вложении');
        app(SyncSupplierStep::class)($deal->fresh());
        $old = $this->invoice();
        app(SyncSupplierStep::class)($deal->fresh());
        $this->assertSame('Оплата счёта', $this->stage($deal), 'первый счёт провёл шаг');
        // Вопрос оплаты менеджеру (как после «Показать счёт менеджеру»).
        app(EnterStage::class)($deal->offer->fresh(), Stage::where('workflow_id', $deal->offer->vendor->workflow(Track::Sale)->id)->where('name', 'Оплата счёта')->firstOrFail());
        $pay = Requirement::where('deal_id', $deal->id)->whereNull('done_at')->firstOrFail();

        // Андрей написал Альфе руками, потом поменяли покупателя.
        $andrey = $this->ours('Добрый день! Прошу перевыставить счёт на ООО «СТРОЙБИЗНЕС», ИНН 6725033188, реквизиты во вложении');
        $this->travel(5)->minutes();
        $this->buyer($deal, 'ООО «СТРОЙБИЗНЕС»');

        $deal = $deal->fresh();
        $position = $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame('Новые реквизиты', $position->stage->name, 'вперёд, а не откатом');
        $this->assertSame('Поменялся покупатель', \App\Offers\OfferEvent::where('offer_id', $deal->offer_id)->where('type', 'stage_entered')->latest('id')->first()->payload['exit']);
        $this->assertNotNull($deal->reissue_at);
        $this->assertSame('unsent', $position->letterStatus());
        $this->assertStringContainsString('Поставщик перевыставит счёт', $pay->fresh()->answer['exit'] ?? '', 'вопрос об оплате закрыт одним ответом');
        // Реквизитов нового нет — письма не написать: вопроса сотруднику нет, шаг просит их у менеджера.
        $this->assertNotNull($deal->requisitesGap());
        $this->assertNull(Cache::get('letter-prompt:'.$this->admin->id), 'без реквизитов вопроса о письме нет');
        $this->assertStringContainsString('template='.\App\Mail\Template::where('name', 'Поставщику: перевыставить счёт')->value('id'), $deal->offer->fresh()->vendorLetterUrl());

        // «Новые реквизиты уже отправлены» видит письмо Андрея после прежнего счёта.
        $this->assertSame($andrey->id, \App\Workflow\Actions\SkipLetter::sentSince($position)?->id);
        // Пересчёт: прежний счёт новый шаг не проходит, письмо Андрея с реквизитами засчитано само.
        app(SyncSupplierStep::class)($deal->fresh());
        $this->assertSame('Новые реквизиты', $this->stage($deal));
        $position = $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame($andrey->id, $position->payload['letter_id'] ?? null);
        app(SyncSupplierStep::class)($deal->fresh());
        $this->assertSame('Новые реквизиты', $this->stage($deal), 'старый счёт и после письма не проходит');

        // Новый счёт — снова «Оплата счёта».
        $new = $this->invoice();
        app(SyncSupplierStep::class)($deal->fresh());
        $this->assertSame('Оплата счёта', $this->stage($deal));
        $this->assertSame($new->id, \App\Offers\OfferEvent::where('offer_id', $deal->offer_id)->where('type', 'stage_entered')->latest('id')->first()->payload['letter'] ?? null);
        $this->assertNotSame($old->id, $new->id);
    }

    public function test_change_after_requisites_letter_waits_new_letter(): void
    {
        $deal = $this->deal('Письмо с реквизитами');
        $this->ours('Добрый день, паспорт для счета во вложении');
        app(SyncSupplierStep::class)($deal->fresh());
        $this->assertSame('sent', $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale)->letterStatus());
        $this->travel(5)->minutes();

        $this->buyer($deal, 'ООО «СТРОЙБИЗНЕС»');

        $position = $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame('Письмо с реквизитами', $position->stage->name, 'шаг на месте');
        $this->assertSame('unsent', $position->letterStatus(), 'письмо снова ждёт');
        $this->assertNotNull($deal->fresh()->reissue_at);
        // Прежнее письмо пересчёт не засчитывает, счёт до нового письма шаг не проходит.
        app(SyncSupplierStep::class)($deal->fresh());
        $this->invoice();
        app(SyncSupplierStep::class)($deal->fresh());
        $position = $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame('Письмо с реквизитами', $position->stage->name);
        $this->assertSame('unsent', $position->letterStatus());
    }

    public function test_after_supplier_paid_buyer_cannot_change(): void
    {
        $deal = $this->deal('Подтверждение оплаты');
        try {
            $this->buyer($deal, 'ООО «СТРОЙБИЗНЕС»');
            $this->fail('покупателя сменили после оплаты поставщику');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Поставщику уже заплатили', $e->errors()['buyer_id'][0]);
        }
        $this->assertSame('Максим Нефёдов', DealContract::for($deal->fresh())->buyer->name);
    }
}
