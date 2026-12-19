<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Offers\SupplierInvoice;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Счёт Альфы при схеме «Через Р.О.С.» (01.12.2026, владелец по 7806/046/03674/26: «что-то не так в ходе сделки с отправкой счёта»;
 * «лучше не текст письма, а сам счёт»): счёт выставлен на Р.О.С., платим мы — «Счёт получен», а не «Показать счёт менеджеру»;
 * менеджеру он не показан, шаг дальше.
 */
class RosSupplierInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ros_deal_takes_supplier_invoice_without_showing_it(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '7806/046/03674/26', 'floor_price' => 1671000, 'asking_price' => 1910000,
            'bids_close_at' => now()->addDay(), 'prices_include_vat' => true]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $stage = fn (string $name) => Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
        app(EnterStage::class)($offer, $stage('Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1900000), $admin, scheme: DealScheme::Ros)->fresh();
        $this->assertFalse($deal->paysSupplierSelf());
        app(EnterStage::class)($offer->fresh(), $stage('Письмо с реквизитами'));

        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'offer_id' => $offer->id, 'subject' => $offer->claim_ref, 'last_message_at' => now()]);
        $letter = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now(), 'subject' => 'RE: 7806/046/03674/26', 'text_body' => 'Добрый день! Внимание!!! Оплата принимается только от плательщика по счету!!!']);
        $letter->attachments()->create(['filename' => '20261123223600.pdf', 'mime' => 'application/pdf', 'size' => 54000, 'is_inline' => false]);
        $pdf = $offer->fresh()->addMediaFromString('%PDF-1.4 test')->usingFileName('20261123223600.pdf')
            ->withCustomProperties(['letter' => $letter->id, 'source' => 'mail'])->toMediaCollection('papers');
        ReplyReview::create(['message_id' => $letter->id, 'deal_id' => $deal->id, 'offer_id' => $offer->id, 'state' => ReplyReview::PENDING]);

        // Плашки письма в ходе сделки нет (03.12.2026): «Счёт получен» — кнопкой строки вкладки «Поставщик ответил», а не «Показать».
        $html = $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->fresh()->number)->assertOk()->getContent();
        $this->assertStringNotContainsString('Показать счёт менеджеру', $html);
        $todo = $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->todo();
        $this->assertSame('reply:invoice', $todo['key']);
        $this->assertSame('Счёт получен', $todo['button']['label']);

        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reviews/invoice')->assertSessionHasNoErrors();
        $pdf = $pdf->fresh();
        $this->assertTrue((bool) $pdf->getCustomProperty(SupplierInvoice::PROP));
        $this->assertFalse((bool) $pdf->getCustomProperty('managers'));
        $this->assertTrue(SupplierInvoice::shown($offer->fresh())->isEmpty());
        $this->assertSame($pdf->id, SupplierInvoice::current($offer->fresh())->first()?->id);
        $this->assertSame('Оплата счёта', $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name);
        $this->assertFalse(ReplyReview::pending()->where('deal_id', $deal->id)->exists());
        // Платят нам на Р.О.С. — «Поставщик подтвердил оплату» в шаге нет (07.12.2026, тот же 7806/046/03674/26).
        $pay = $stage('Оплата счёта');
        $this->assertFalse($pay->exitsFor(\App\Workflow\Actor::Staff, $deal->fresh())->contains('label', \App\Workflow\Presets\Route::SUPPLIER_PAID));
        $deal->forceFill(['scheme' => DealScheme::Insurer])->save();
        $this->assertTrue($pay->fresh()->exitsFor(\App\Workflow\Actor::Staff, $deal->fresh())->contains('label', \App\Workflow\Presets\Route::SUPPLIER_PAID));
        $deal->forceFill(['scheme' => DealScheme::Ros, 'created_at' => now()->subDays(10)])->save();

        // Р.О.С. перевёл Альфе раньше, чем мы подтвердили оплату покупателя (19.12.2026, тот же 7806/046/03674/26): наше «ТС оплачено»
        // 08.12, их «Денежные средства на счету» 11.12 — «Оплачено поставщику» 08.12 сразу, оплата покупателя не трогается; дошла сделка
        // до «Перевода поставщику» — шаг проходит сам, «Подтверждение оплаты» — по тому же письму.
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'date_at' => now()->subDays(3), 'subject' => 'Re: RE: 7806/046/03674/26', 'text_body' => 'Добрый день, ТС оплачено. Прошу подтвердить поступление ДС.']);
        $funds = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now()->subDay(), 'subject' => 'RE: RE: 7806/046/03674/26',
            'text_body' => 'Добрый день! Денежные средства на счету компании, прошу подготовить и подписать с контрагентом ДКП, после чего передать поврежденное ТС.']);
        \App\Offers\Events\InsurerReplied::dispatch($deal->fresh(), $funds->fresh());
        $deal = $deal->fresh();
        $this->assertSame(now()->subDays(3)->toDateString(), $deal->supplier_paid_at?->toDateString());
        $this->assertNull($deal->paid_in_at);
        $this->assertSame('Оплата счёта', $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name);
        // «В МРЦ с покупателем подписан ДКП» раньше, чем сделка дошла до подписания (19.12.2026, 0531/046/00651/26): пока ждём оплату
        // покупателя — ничего, вошли в «Подготовку договора» — шаги подписания проходятся сами. Вопрос и условие — не подписание.
        $say = fn (string $text) => new Message(['text_body' => $text]);
        $this->assertTrue(\App\Offers\SigningLetter::signed($say('Добрый день! ДКП подписан скан доверенности и ДКП во вложении')));
        $this->assertTrue(\App\Offers\SigningLetter::signed($say('Добрый день! В МРЦ покупатель предоставил ДКП, подписанный с их стороны в 3-х экз.')));
        $this->assertFalse(\App\Offers\SigningLetter::signed($say('Кто-то приехал без документов. Просьба сообщить ДКП подписан? Будут документы?')));
        $this->assertFalse(\App\Offers\SigningLetter::signed($say('Выдача будет, но не раньше, чем проинформируют из ф-ла, что ДКП подписан.')));
        $this->assertFalse(\App\Offers\SigningLetter::signed($say('Прошу уведомить по факту подписания ДКП.')));
        $this->assertFalse(\App\Offers\SigningLetter::signed($say('ДКП не подписан, покупатель не приехал.')));
        $signed = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now(), 'subject' => 'RE: 7806/046/03674/26',
            'text_body' => 'Добрый день! В МРЦ с покупателем подписан ДКП. ( скан в убытке) При обращении покупателя, просьба выдать ТС, и рег. документы.']);
        \App\Offers\Events\InsurerReplied::dispatch($deal->fresh(), $signed->fresh());
        $this->assertNull($deal->fresh()->contract_signed_at);
        $this->assertSame('Оплата счёта', $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name);
        app(EnterStage::class)($offer->fresh(), $stage('Перевод поставщику'));
        $this->assertNotNull($deal->fresh()->contract_signed_at);
        $this->assertFalse($offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->aboutContract());
    }
}
