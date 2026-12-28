<?php

namespace Tests\Feature;

use App\Http\Middleware\TouchSeen;
use App\Mail\Events\MessageSent;
use App\Mail\Message;
use App\Mail\Template;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\ExtraAsk;
use App\Offers\ExtraRequest;
use App\Offers\ExtraWant;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Доп. запрос поставщику (17.11.2026, CTTM Cargoline 5491/046/00861/26): фразы галок одним письмом, и — молчаливое и дорогое —
 * запрос не считается письмом этапа: иначе «Подтверждаем актуальность» стояло бы «ушло», а ушёл только запрос ПТС.
 */
class ExtraRequestTest extends TestCase
{
    use RefreshDatabase;

    private function pick(string ...$names)
    {
        return Template::requests()->whereIn('name', $names)->get();
    }

    public function test_phrases_join_into_one_request(): void
    {
        $this->assertSame('прислать ПТС и согласовать осмотр', ExtraRequest::phrase($this->pick('Согласовать осмотр', 'Запросить ПТС')));
        $this->assertSame('прислать ПТС, справку о закрытии лизинга и согласовать осмотр', ExtraRequest::phrase($this->pick('Запросить ПТС', 'Справка о закрытии лизинга', 'Согласовать осмотр')));
        $this->assertSame('снять залог и ограничения на регистрационные действия', ExtraRequest::phrase($this->pick('Снять залог', 'Ограничения рег. действий')));
        $this->assertSame('записать на подписание документов в Москве', ExtraRequest::phrase($this->pick('Подписание в городе'), 'в Москве'));
    }

    public function test_request_letter_is_not_the_stage_letter(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00861/26', 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer, $manager, 1000000), $admin, scheme: DealScheme::Prime);
        $position = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
        $this->assertSame('unsent', $position()->letterStatus());

        DB::table('mail_accounts')->insert(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $picked = $this->pick('Запросить ПТС', 'Согласовать осмотр');
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', ['account' => 'deal', 'to' => 'implementation@alfastrah.ru', 'subject' => $offer->claim_ref,
            'body' => '<div>Просьба прислать ПТС и согласовать осмотр перед оплатой.</div>', 'offer' => $offer->id, 'extra' => $picked->pluck('id')->all()])->assertRedirect();

        $letter = Message::where('direction', 'out')->latest('id')->firstOrFail();
        $this->assertSame('прислать ПТС и согласовать осмотр', $letter->requests['text']);
        $this->assertSame($offer->id, Thread::find($letter->thread_id)->offer_id);
        $this->assertTrue($offer->events()->where('type', OfferEventType::ExtraRequest)->exists());
        // Менеджеру сделки — в чат: он знает, что ПТС и осмотр уже запросили.
        $this->assertTrue(\App\Chats\Message::where('text', 'Попросили поставщика прислать ПТС и согласовать осмотр')->exists());

        // Запрос ушёл — письмо этапа по-прежнему не отправлено.
        MessageSent::dispatch($letter);
        $this->assertSame('unsent', $position()->letterStatus());

        // Обычное письмо поставщику — оно и есть письмо этапа.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', ['account' => 'deal', 'to' => 'implementation@alfastrah.ru', 'subject' => $offer->claim_ref,
            'body' => '<div>Подтверждаем актуальность</div>', 'offer' => $offer->id])->assertRedirect();
        $plain = Message::where('direction', 'out')->latest('id')->firstOrFail();
        $this->assertNull($plain->requests);
        MessageSent::dispatch($plain);
        $this->assertSame('sent', $position()->letterStatus());

        // Блок над письмами: последний запрос, ответа пока нет.
        $last = ExtraRequest::last(Message::whereIn('id', [$letter->id, $plain->id])->get());
        $this->assertSame('прислать ПТС и согласовать осмотр', $last['text']);
        $this->assertNull($last['answered']);
    }

    /**
     * Подтверждение с галками доп. запроса (30.11.2026, Beiben Z691/046/08214/26): письмо о покупке и просьба — одним письмом, оно
     * засчитано и шагу, и просьбе; до «Беру в работу» — «перед принятием решения».
     */
    public function test_bid_request_goes_with_the_purchase_letter(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'Z691/046/08214/26', 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $picked = $this->pick('Запросить ПТС', 'Согласовать осмотр');
        $bid = app(PlaceBid::class)($offer, $manager, 1000000);
        $bid->forceFill(['extra_picks' => $picked->pluck('id')->all()])->save();
        app(AcceptBid::class)($bid, $admin, scheme: DealScheme::Prime);
        $offer->refresh();
        $position = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
        $this->assertSame('Письмо о покупке', $position()->stage->name);
        $ask = ExtraAsk::where('deal_id', $offer->deal->id)->firstOrFail();
        $this->assertSame(ExtraAsk::WANTED, $ask->phase());

        // Окно письма шага — с галками просьбы, одним текстом, до «Беру в работу» — «перед принятием решения».
        $url = $offer->vendorLetterUrl();
        $this->assertStringContainsString('&extra=1', $url);
        $this->assertSame($url, ExtraWant::letterUrl($ask, $offer));
        $body = ExtraRequest::withLetter('Выражаем интерес в покупке ТС за 1 000 000 ₽', $offer, $picked);
        $this->assertSame("Выражаем интерес в покупке ТС за 1 000 000 ₽.\n\nПросьба прислать ПТС и согласовать осмотр перед принятием решения.", $body);

        DB::table('mail_accounts')->insert(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $this->withoutMiddleware(TouchSeen::class)->actingAs($admin)->withHeader('Turbo-Frame', 'letters-frame')->get('http://crm.xcar.localhost'.$url)->assertOk()->assertSee('на стоянку, прислать ПТС и согласовать осмотр перед принятием решения.', false);
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', ['account' => 'deal', 'to' => 'implementation@alfastrah.ru', 'subject' => $offer->claim_ref,
            'body' => '<div>'.$body.'</div>', 'offer' => $offer->id, 'template' => (string) $position()->stage->template_id, 'extra' => $picked->pluck('id')->all()])->assertRedirect();
        $letter = Message::where('direction', 'out')->latest('id')->firstOrFail();
        $this->assertTrue($letter->requests['stage']);
        MessageSent::dispatch($letter);

        // Шаг — письмо ушло, просьба — ждём ответа поставщика на это письмо.
        $this->assertSame('sent', $position()->letterStatus());
        $this->assertSame(ExtraAsk::SUPPLIER, $ask->fresh()->phase());
        $this->assertSame($letter->id, $ask->fresh()->message_id);
    }

    /**
     * «Доп. запрос» в письме о покупке у любой машины (28.12.2026, Андрей): «Комплектность и подмены» отмечена сразу и сделку не
     * держит, сняли — прежнее письмо, в списке только уместное до покупки; с другой галкой —
     * одно письмо, засчитано шагу, просьба ждёт поставщика.
     */
    public function test_purchase_letter_takes_requests_without_the_managers_ask(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Иван', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        DB::table('mail_accounts')->insert(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $sold = function (string $claim) use ($vendor, $manager, $admin) {
            $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => $claim, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
            $offer->forceFill(['state' => OfferState::Open])->save();
            $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
            app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
            app(AcceptBid::class)(app(PlaceBid::class)($offer, $manager, 1000000), $admin, scheme: DealScheme::Prime);

            return $offer->refresh();
        };
        $send = function (Offer $offer, array $more) use ($admin) {
            $this->actingAs($admin)->post('http://crm.xcar.localhost/work/mail', ['account' => 'deal', 'to' => 'implementation@alfastrah.ru', 'subject' => $offer->claim_ref,
                'body' => '<div>Выражаем интерес в покупке ТС</div>', 'offer' => $offer->id, 'template' => (string) $offer->position()->stage->template_id] + $more)->assertRedirect()->assertSessionHasNoErrors();
            $letter = Message::where('direction', 'out')->latest('id')->firstOrFail();
            MessageSent::dispatch($letter);

            return $letter;
        };
        $picked = $this->pick('Согласовать осмотр');
        $frame = fn (string $url) => $this->withoutMiddleware(TouchSeen::class)->actingAs($admin)->withHeader('Turbo-Frame', 'letters-frame')->get('http://crm.xcar.localhost'.$url)->assertOk();

        // По умолчанию — только комплектность, без «перед принятием решения»; пилюли шаблонов на месте; ушло — просьба не заведена.
        $plain = $sold('Z691/046/00001/26');
        $url = $plain->vendorLetterUrl();
        $this->assertStringNotContainsString('extra=1', $url);
        $frame($url)->assertSee('compose-extra"', false)->assertSee('compose-templates', false)->assertSee('Просьба сообщить о полной комплектности и отсутствии подмен согласно акту приёма-передачи на стоянку.', false)
            ->assertSee('Согласовать осмотр')->assertDontSee('Подтвердить оплату')->assertDontSee('Контакты филиала для вывоза')->assertDontSee('перед принятием решения', false);
        // Сняли в шторке — письмо без просьбы.
        $frame($url.'&extra=1&picked=1')->assertSee('compose-extra"', false)->assertDontSee('name="extra[]"', false)->assertDontSee('Просьба сообщить', false);
        $this->assertNull($send($plain, ['extra' => $this->pick('Комплектность и подмены')->pluck('id')->all()])->requests);
        $this->assertSame('sent', $plain->fresh()->position()->letterStatus());
        $this->assertSame(0, ExtraAsk::where('offer_id', $plain->id)->count());

        // С галкой: одно письмо, шаг засчитан, просьба ждёт поставщика.
        $asked = $sold('Z691/046/00002/26');
        $frame($asked->vendorLetterUrl().'&extra=1&picked=1&pick[]='.$picked->first()->id)->assertSee('согласовать осмотр перед принятием решения', false)->assertSee('name="extra[]"', false);
        $letter = $send($asked, ['extra' => $picked->pluck('id')->all()]);
        $this->assertTrue($letter->requests['stage']);
        $this->assertSame('sent', $asked->fresh()->position()->letterStatus());
        $this->assertSame(ExtraAsk::SUPPLIER, ExtraAsk::where('offer_id', $asked->id)->sole()->phase());
    }

    /**
     * «Уже написали» (24.12.2026, Dongfeng Y-001-523353/25/1): обычное письмо поставщику после просьбы менеджера засчитывает только
     * сотрудник, письмо до просьбы и письмо не поставщику — нет; ответ, пришедший раньше нажатия, не теряется.
     */
    public function test_plain_letter_is_credited_to_the_managers_request(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Абсолют тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'Y-001-523353/25/1', 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay(), 'contact_email' => 'chukanova@absolut-test.ru']);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $bid = app(PlaceBid::class)($offer, $manager, 1000000);
        $bid->forceFill(['extra_picks' => $this->pick('Запросить ПТС', 'Согласовать осмотр')->pluck('id')->all()])->save();
        app(AcceptBid::class)($bid, $admin, scheme: DealScheme::Prime);
        $offer->refresh();
        $ask = ExtraAsk::where('deal_id', $offer->deal->id)->firstOrFail();
        $ask->update(['asked_at' => now()->subHours(3), 'frozen_at' => now()->subHours(3)]);

        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'offer_id' => $offer->id, 'subject' => $offer->claim_ref, 'last_message_at' => now()]);
        $write = function (string $direction, string $to, $at, string $text) use ($thread, $account) {
            $m = Message::create(['thread_id' => $thread->id, 'account_id' => $account, 'direction' => $direction, 'subject' => 'Re', 'text_body' => $text,
                'from_email' => $direction === 'out' ? 'deal@xcar.ru' : 'chukanova@absolut-test.ru', 'date_at' => $at] + ($direction === 'out' ? ['send_state' => 'sent', 'sent_at' => $at] : []));
            $m->addresses()->create(['kind' => 'to', 'email' => $to]);

            return $m;
        };
        $write('out', 'chukanova@absolut-test.ru', now()->subHours(5), 'До просьбы');
        $write('out', 'driver@example.com', now()->subHour(), 'Не поставщику');
        $this->assertNull(ExtraWant::letterSince($ask->fresh()));
        $url = "http://crm.xcar.localhost/offers/{$offer->number}/extra-asks/{$ask->id}/credit";
        $this->withoutMiddleware(TouchSeen::class)->actingAs($admin)->post($url)->assertSessionHasErrors('extra');
        $this->assertSame(ExtraAsk::WANTED, $ask->fresh()->phase());

        $letter = $write('out', 'chukanova@absolut-test.ru', now()->subMinutes(50), 'Прошу прислать ПТС и согласовать осмотр');
        $reply = $write('in', 'deal@xcar.ru', now()->subMinutes(20), 'ПТС во вложении, осмотр завтра');
        $this->actingAs($admin)->post($url)->assertSessionHasNoErrors();
        $ask->refresh();
        $this->assertSame($letter->id, $ask->message_id);
        $this->assertSame($reply->id, $ask->answer_message_id);
        $this->assertSame(ExtraAsk::SHOW, $ask->phase());
        $this->actingAs($admin)->post($url)->assertSessionHasErrors('extra');

        // Рассылка о лоте — не ответ (28.12.2026, Camry Z691/046/14297/26), ответ по делу и рассылка с файлом — ответ.
        $settle = app(\App\Offers\Actions\SettleExtraAsk::class);
        $settle->reopen($ask, $admin);
        $this->travel(5)->minutes();
        $lot = $write('in', 'deal@xcar.ru', now(), 'Добрый день! ГОТС поступили на реализацию. Подтвердить актуальность предложения необходимо до 30.12');
        $settle->answered($offer, $lot);
        $this->assertSame(ExtraAsk::SUPPLIER, $ask->fresh()->phase());
        $this->assertStringStartsWith('Ждём поставщика', $ask->fresh()->status());
        $settle->answered($offer, $write('in', 'deal@xcar.ru', now(), 'Осмотр согласован на завтра'));
        $this->assertSame(ExtraAsk::SHOW, $ask->fresh()->phase());
        $settle->reopen($ask, $admin);
        $this->travel(5)->minutes();
        $lot = $write('in', 'deal@xcar.ru', now(), 'ГОТС поступили на реализацию');
        $lot->attachments()->create(['filename' => 'ptc.pdf', 'mime' => 'application/pdf', 'size' => 10, 'path' => 'x/ptc.pdf', 'is_inline' => false]);
        $settle->answered($offer, $lot->fresh());
        $this->assertSame(ExtraAsk::SHOW, $ask->fresh()->phase());
    }
}
