<?php

namespace Tests\Feature;

use App\Tasks\Task;
use App\Tasks\Kind;
use App\Tasks\Actions\TickTasks;
use App\Offers\Bid;
use App\Notifications\TaskNotice;
use App\Http\Admin\OfferController;
use App\Notifications\CounterAnsweredNotice;
use App\Notifications\CounterOfferedNotice;
use App\Offers\Actions\MakeCounter;
use App\Offers\Actions\PlaceBid;
use App\Offers\BidState;
use App\Offers\CounterState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Telegram\UpdateHandler;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Подтверждение ниже порога и контрпредложение (26.10.2026). Закупочная 900 000, продажная 1 000 000: порог 960 000,
 * недопустимо ниже 920 000. Ошибка тут молчалива и дорога: машина уходит в сделку по чужой цене или не той стороне.
 */
class BidCounterTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'http://xcar.localhost';

    private const CRM = 'http://crm.xcar.localhost';

    private User $admin;

    private User $roman;

    private User $denis;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->roman = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->denis = User::create(['name' => 'Денис', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        foreach ([$this->roman, $this->denis] as $m) {
            $offer->viewers()->firstOrCreate(['user_id' => $m->id], ['opens_at' => now()]);
        }
        $this->offer = $offer->fresh();
    }

    public function test_zones(): void
    {
        $this->assertSame(960000, $this->offer->minBid());
        $this->assertSame(920000, $this->offer->hardMinBid());
        $this->assertSame('ok', $this->offer->bidZone(960000));
        $this->assertSame('low', $this->offer->bidZone(950000));
        $this->assertSame('bad', $this->offer->bidZone(919000));
        // Вдвое выше цены продажи — «Проверьте сумму» (лишний ноль, 02.11.2026).
        $this->assertSame('high', $this->offer->bidZone(2000000));
        $this->assertSame('ok', $this->offer->bidZone(1990000));
        // Узкий спред: что принималось, не становится недопустимым — но ниже закупочной + 20 000 спрашивает «Вы уверены?»
        // (02.11.2026, `PriceGuardTest`).
        $narrow = new Offer(['floor_price' => 900000, 'asking_price' => 910000]);
        $this->assertSame('low', $narrow->bidZone($narrow->minBid()));
        // Без закупочной красной зоны нет.
        $this->assertNull((new Offer(['asking_price' => 1000000]))->hardMinBid());
    }

    public function test_low_bid_needs_consent_and_bad_is_refused(): void
    {
        $url = self::SITE.'/offers/'.$this->offer->number.'/confirm';
        $this->actingAs($this->roman)->post($url, ['amount' => '915 000'])->assertSessionHasErrors(['amount' => PlaceBid::TOO_LOW]);
        $this->actingAs($this->roman)->post($url, ['amount' => '950 000'])->assertSessionHasErrors(['amount' => PlaceBid::NEEDS_CONSENT]);
        $this->assertSame(0, $this->offer->bids()->count());

        $this->actingAs($this->roman)->post($url, ['amount' => '950 000', 'low_ok' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(950000, $this->offer->bids()->first()->amount);

        $this->actingAs($this->roman)->postJson($url.'/check', ['amount' => '950000'])->assertExactJson(['zone' => 'low']);
        $this->actingAs($this->roman)->postJson($url.'/check', ['amount' => '980000'])->assertExactJson(['zone' => 'ok']);
    }

    /**
     * Согласие сделку не открывает (24.12.2026, владелец по Z691/046/10462/26: сделка открылась ночью сама, и поставщику четыре дня не
     * писали): машина в «Есть подтверждения» первой группой, срочная задача, «Принять» — за человеком.
     */
    public function test_agree_to_counter_waits_for_accept_at_counter_price(): void
    {
        Notification::fake();
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 965000);

        $this->actingAs($this->admin)->post(self::CRM.'/confirmations/'.$bid->id.'/counter', ['counter_amount' => '970 000', 'counter_comment' => 'Чуть выше'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($bid->fresh()->hasPendingCounter());
        Notification::assertSentTo($this->roman, CounterOfferedNotice::class);

        // Чужой менеджер ответить не может.
        $this->actingAs($this->denis)->post(self::SITE.'/confirmations/'.$bid->id.'/counter/answer', ['agree' => '1'])->assertSessionHasErrors('counter');

        $this->actingAs($this->roman)->post(self::SITE.'/confirmations/'.$bid->id.'/counter/answer', ['agree' => '1'])->assertSessionHasNoErrors();
        $bid = $bid->fresh();
        $this->assertSame(BidState::Active, $bid->state);
        $this->assertSame(CounterState::Accepted, $bid->counter_state);
        $this->assertSame(970000, (int) $bid->amount);
        $offer = $this->offer->fresh();
        $this->assertNull($offer->deal);
        $this->assertFalse($offer->bidsOpen(), 'приём закрыт: машина обещана');
        $this->assertSame(5, OfferController::pickGroup(OfferController::scopeFor('bids', Offer::query())->select('offers.*')->selectRaw(Bid::AGREED_SQL.' as agreed_bid')->findOrFail($offer->id)));

        // Менеджер согласованное не меняет и не отзывает.
        $this->actingAs($this->roman)->post(self::SITE.'/offers/'.$offer->number.'/confirm', ['amount' => '960 000']);
        try {
            app(\App\Offers\Actions\WithdrawBid::class)($bid, $this->roman);
            $this->fail('согласованное подтверждение отозвано');
        } catch (ValidationException) {
        }
        $this->assertSame([970000, BidState::Active], [(int) $bid->fresh()->amount, $bid->fresh()->state]);

        // Одна срочная задача, красная сразу; «Срок вышел» следом не приходит, утром напоминает.
        \App\Tasks\Sync::only([$offer->id]);
        $task = Task::open()->where('offer_id', $offer->id)->sole();
        $this->assertSame([Kind::AcceptAgreed, true, true], [$task->kind, (bool) $task->urgent, $task->due_at->lte(now())]);
        $this->assertTrue($task->users->contains($this->admin));
        app(TickTasks::class)();
        Notification::assertSentToTimes($this->admin, TaskNotice::class, 1);
        $this->travelTo(now('Europe/Moscow')->addDay()->setTime(9, 0));
        app(TickTasks::class)();
        Notification::assertSentToTimes($this->admin, TaskNotice::class, 1);
        $this->travelTo(now('Europe/Moscow')->setTime(10, 1));
        app(TickTasks::class)();
        app(TickTasks::class)();
        Notification::assertSentToTimes($this->admin, TaskNotice::class, 2);

        $this->actingAs($this->admin)->post(self::CRM.'/confirmations/'.$bid->id.'/accept', ['to' => 'deal', 'supplier_vat' => 0, 'pickup' => 'us', 'scheme' => 'prime'])->assertSessionHasNoErrors();
        $deal = $this->offer->fresh()->deal;
        \App\Tasks\Sync::only([$offer->id]);
        $this->assertFalse(Task::open()->whereKey($task->id)->exists());
        $this->assertSame(970000, $deal->amount);
        $this->assertTrue($deal->buyer->is($this->roman));
        Notification::assertSentTo($this->admin, CounterAnsweredNotice::class);
    }

    /** Отказ от контрпредложения снимает подтверждение (19.11.2026, владелец: «остаётся его цена — как-то неправильно»). */
    public function test_decline_withdraws_bid(): void
    {
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        app(MakeCounter::class)($bid, $this->admin, 970000);

        $this->actingAs($this->roman)->post(self::SITE.'/confirmations/'.$bid->id.'/counter/answer', ['agree' => '0'])->assertSessionHasNoErrors();
        $bid = $bid->fresh();
        $this->assertSame(BidState::Withdrawn, $bid->state);
        $this->assertSame(CounterState::Declined, $bid->counter_state);
        $this->assertNull($this->offer->fresh()->deal);
    }

    /**
     * Контрпредложение резерву при идущей сделке (19.11.2026, владелец: «Тужиков передумал»; «сразу ему, сделка Тужикова
     * отменяется»): согласие передаёт машину резерву, прежняя сделка отменяется.
     */
    public function test_reserve_counter_agree_hands_deal_over(): void
    {
        $denis = app(PlaceBid::class)($this->offer, $this->denis, 980000);
        $roman = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        app(\App\Offers\Actions\AcceptBid::class)($denis, $this->admin, scheme: \App\Offers\DealScheme::resolve($this->offer->fresh(), null));
        $first = $this->offer->fresh()->deal;
        $this->assertSame($this->denis->id, $first->buyer_id);

        $this->actingAs($this->admin)->post(self::CRM.'/confirmations/'.$roman->id.'/counter', ['counter_amount' => '990 000'])->assertSessionHasNoErrors();
        $this->assertSame(CounterState::Pending, $roman->fresh()->counter_state);

        $this->actingAs($this->roman)->post(self::SITE.'/confirmations/'.$roman->id.'/counter/answer', ['agree' => '1'])->assertSessionHasNoErrors();
        $deal = $this->offer->fresh()->deal;
        $this->assertSame($this->roman->id, $deal->buyer_id);
        $this->assertSame(990000, (int) $roman->fresh()->amount);
        $this->assertFalse($first->fresh()->isActive());
    }

    /** «Напомнить через…» (19.11.2026): в срок контрпредложение приходит снова, напоминание снимается. */
    public function test_counter_remind(): void
    {
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        app(MakeCounter::class)($bid, $this->admin, 970000);
        Notification::fake();

        $this->actingAs($this->roman)->post(self::SITE.'/confirmations/'.$bid->id.'/counter/remind', ['when' => '2'])->assertSessionHasNoErrors();
        $this->assertNotNull($bid->fresh()->counter_remind_at);
        $this->assertSame(0, app(\App\Offers\Actions\RemindCounter::class)());

        $this->travel(3)->hours();
        $this->assertSame(1, app(\App\Offers\Actions\RemindCounter::class)());
        Notification::assertSentTo($this->roman, CounterOfferedNotice::class);
        $this->assertNull($bid->fresh()->counter_remind_at);
    }

    public function test_one_live_counter_and_rebid_kills_it(): void
    {
        $roman = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        $denis = app(PlaceBid::class)($this->offer, $this->denis, 962000);
        app(MakeCounter::class)($roman, $this->admin, 975000);
        app(MakeCounter::class)($denis, $this->admin, 970000);
        $this->assertSame(CounterState::Withdrawn, $roman->fresh()->counter_state);
        $this->assertTrue($denis->fresh()->hasPendingCounter());

        // Не выше цены менеджера — нельзя.
        $this->expectException(ValidationException::class);
        try {
            // Денис подтвердил заново — прежнее подтверждение заменено, контр к нему погас.
            app(PlaceBid::class)($this->offer->fresh(), $this->denis, 968000);
            $this->assertFalse($denis->fresh()->hasPendingCounter());
        } finally {
            app(MakeCounter::class)($roman->fresh(), $this->admin, 965000);
        }
    }

    public function test_answer_from_telegram_buttons(): void
    {
        config(['xcar.telegram.token' => 'test-token', 'xcar.mercure.hub' => '']);
        $sent = [];
        $n = 70;
        Http::fake(['api.telegram.org/*' => function ($r) use (&$sent, &$n) {
            $sent[] = $r->url().' '.$r->body();

            return Http::response(['ok' => true, 'result' => ['message_id' => ++$n]]);
        }]);
        $this->roman->forceFill(['telegram_chat_id' => 777, 'telegram_linked_at' => now()])->save();
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        app(MakeCounter::class)($bid, $this->admin, 970000);
        // Уведомление ушло в бот с кнопками ответа.
        $this->assertTrue(collect($sent)->contains(fn ($s) => str_contains($s, 'sendMessage') && str_contains($s, 'counter%3A'.$bid->id.'%3Ayes') || str_contains($s, 'counter:'.$bid->id.':yes')));

        $press = fn (string $from, string $action) => app(UpdateHandler::class)->handle(['update_id' => random_int(1, 9999), 'callback_query' => [
            'id' => 'q', 'from' => ['id' => (int) $from], 'data' => "counter:{$bid->id}:{$action}", 'message' => ['message_id' => 1, 'chat' => ['id' => (int) $from]]]]);
        $press('888', 'sure'); // чужой — мимо
        $this->assertTrue($bid->fresh()->hasPendingCounter());
        $press('777', 'yes'); // переспрашивает, сделки нет
        $this->assertNull($this->offer->fresh()->deal);
        $press('777', 'sure');
        $this->assertSame([970000, CounterState::Accepted], [(int) $bid->fresh()->amount, $bid->fresh()->counter_state]);
        $this->assertNull($this->offer->fresh()->deal, 'сделку открывает «Принять»');
    }

    /** «Согласен» за менеджера в CRM — сразу шторка «Принять» этого подтверждения. */
    public function test_agree_for_manager_opens_accept_sheet(): void
    {
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 965000);
        app(MakeCounter::class)($bid, $this->admin, 970000);
        $this->actingAs($this->admin)->post(self::CRM.'/confirmations/'.$bid->id.'/counter/answer', ['agree' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('open_sheet', 'give-bid-'.$bid->id);
        $this->assertNull($this->offer->fresh()->deal);
    }

    public function test_admin_fixes_typo_in_bid_amount(): void
    {
        $bid = app(PlaceBid::class)($this->offer, $this->roman, 9_600_000, lowOk: true);
        $this->assertSame('high', $this->offer->bidZone(9_600_000));
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/confirmations/'.$bid->id.'/amount', ['amount' => '960 000'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(960000, $bid->fresh()->amount);
        $this->assertSame(BidState::Active, $bid->fresh()->state);
        // Менеджеру сюда нельзя.
        $this->actingAs($this->roman)->post('http://crm.xcar.localhost/confirmations/'.$bid->id.'/amount', ['amount' => '1'])->assertStatus(403);
    }

    /** Сделка Романа за 1 000 000 при закупочной 900 000, платит страховой сам — как у Андрея с Mercedes (28.12.2026, `Offers\PriceTalk`). */
    private function priceDeal(): \App\Offers\Deal
    {
        $bid = app(PlaceBid::class)($this->offer->fresh(), $this->roman, 1000000);
        $this->actingAs($this->admin)->post(self::CRM.'/confirmations/'.$bid->id.'/accept', ['to' => 'deal', 'supplier_vat' => 0, 'pickup' => 'us', 'scheme' => 'prime'])->assertSessionHasNoErrors();
        $deal = $this->offer->fresh()->deal;
        app(\App\Offers\Actions\UpdateDealMoney::class)($deal, $this->admin, 30000, \App\Offers\DealScheme::Insurer);

        return $deal->fresh();
    }

    private function priceAsk(\App\Offers\Deal $deal, array $data, ?User $by = null): \Illuminate\Testing\TestResponse
    {
        $talk = \App\Offers\PriceTalk::where('deal_id', $deal->id)->latest('id')->first();
        $by ??= $this->admin;

        return $this->actingAs($by)->post(($by->is($this->admin) ? self::CRM.'/work' : self::SITE).'/deals/'.$deal->id.'/price-talk', $data + ['talk' => $talk?->id, 'seen' => $talk?->price]);
    }

    public function test_price_talk_rounds_and_money_once_at_the_end(): void
    {
        Notification::fake();
        config(['xcar.yookassa.shop_id' => '1', 'xcar.yookassa.secret' => 'test']);
        $deal = $this->priceDeal();
        $talk = fn () => \App\Offers\PriceTalk::where('deal_id', $deal->id)->latest('id')->first();
        $this->priceAsk($deal, ['do' => 'open', 'price' => ''])->assertSessionHasNoErrors();
        $this->assertSame('asked', $talk()->state);
        // Второй не открыть; ход менеджера — задачи у нас нет.
        $this->priceAsk($deal, ['do' => 'open', 'price' => '950 000'])->assertSessionHasErrors('talk');
        \App\Tasks\Sync::only([$deal->offer_id]);
        $this->assertFalse(Task::open()->where('kind', Kind::PriceTalk->value)->exists());
        Notification::assertSentTo($this->roman, \App\Notifications\PriceTalkNotice::class, fn ($n) => $n->title() === 'Какую цену предлагает покупатель?' && ! str_contains(json_encode($n->toTelegram(), JSON_UNESCAPED_UNICODE), '900'));

        $this->priceAsk($deal, ['do' => 'price', 'price' => '1 000 000'], $this->roman)->assertSessionHasErrors('price');
        $this->priceAsk($deal, ['do' => 'price', 'price' => '920 000'], $this->roman)->assertSessionHasNoErrors();
        $this->assertSame(['proposed', 920000], [$talk()->state, $talk()->price]);
        \App\Offers\TabIndex::rebuild();
        \App\Tasks\Sync::only([$deal->offer_id]);
        $task = Task::open()->where('kind', Kind::PriceTalk->value)->sole();
        $this->assertTrue($task->urgent && $task->users->contains($this->admin));
        $this->assertTrue(Task::open()->where('offer_id', $deal->offer_id)->where('kind', '!=', Kind::PriceTalk->value)->exists(), 'дело шага идёт своей задачей');
        Notification::assertSentTo($this->admin, \App\Notifications\PriceTalkAnsweredNotice::class);

        $this->priceAsk($deal, ['do' => 'counter', 'price' => '910 000'])->assertSessionHasErrors('price');
        $this->priceAsk($deal, ['do' => 'counter', 'price' => '960 000'])->assertSessionHasNoErrors();
        // Окно с прежней ценой — отказ, а не согласие с чужой.
        $this->priceAsk($deal, ['do' => 'agree', 'seen' => 920000], $this->roman)->assertSessionHasErrors('talk');
        $this->priceAsk($deal, ['do' => 'agree'], $this->roman)->assertSessionHasNoErrors();
        $this->priceAsk($deal, ['do' => 'agree'], $this->roman)->assertSessionHasErrors('talk');
        $this->assertSame(['agreed', 1000000], [$talk()->state, (int) $deal->fresh()->amount]);
        $this->assertTrue(\App\Offers\PriceTalk::settling($deal->fresh()));
        // Деньги не поделены: ссылку на прежнюю сумму не отправить и по ней не заплатить.
        $bill = $deal->fresh()->issuedInvoices()->where('state', \App\Billing\InvoiceState::Issued)->firstOrFail();
        $bill->update(['shown_at' => null]);
        try {
            app(\App\Offers\Actions\ShowToManager::class)->invoice($deal->fresh(), $bill, $this->admin);
            $this->fail('ссылка ушла по прежней сумме');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('show', $e->errors());
        }
        $link = $bill->openLink() ?? $bill->payLinks()->create(['code' => 'priceta2kabc', 'payer_kind' => \App\Billing\Acquiring\PayerKind::Self, 'amount' => $bill->total, 'state' => \App\Billing\Acquiring\PayLinkState::Open]);
        $this->get(self::SITE.'/pay/'.$link->code)->assertOk()->assertSee('Сумма обновляется')->assertDontSee('Почта для чека');
        $this->post(self::SITE.'/pay/'.$link->code, ['email' => 'a@example.com', 'via' => 'card'])->assertSessionHasErrors('link');

        $this->actingAs($this->admin)->put(self::CRM.'/work/deals/'.$deal->id.'/money', ['talk' => $talk()->id, 'seen' => 960000, 'sum' => '1 000 000', 'commission' => '25 000', 'reward_in_sum' => '1', 'money_sig' => $deal->fresh()->moneySig()])->assertSessionHasNoErrors();
        $fresh = $deal->fresh();
        $this->assertSame(['done', 960000, 25000, 900000], [$talk()->state, (int) $fresh->amount, (int) $fresh->commission, (int) $fresh->cost]);
        $this->assertSame(960000, (int) $fresh->bid->amount);
        $chat = $talk()->chat();
        $said = $chat->messages()->orderBy('seq')->pluck('text')->map(fn ($t) => str_replace("\u{a0}", ' ', (string) $t))->all();
        $this->assertSame(['Какую цену предлагает покупатель?', 'Предлагаю 920 000 ₽', 'Контрпредложение 960 000 ₽', 'Согласен', 'Цена 960 000 ₽ согласована'],
            array_values(array_filter($said, fn ($t) => preg_match('/^(Какую цену|Предлагаю|Контрпредложение|Согласен|Цена )/u', $t))));
        \App\Tasks\Sync::only([$deal->offer_id]);
        $this->assertFalse(Task::open()->where('kind', Kind::PriceTalk->value)->exists());
    }

    public function test_price_talk_keep_and_who_may(): void
    {
        $deal = $this->priceDeal();
        $lisa = User::create(['name' => 'Лиза', 'phone' => '79000000050', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $this->actingAs($lisa)->post(self::CRM.'/work/deals/'.$deal->id.'/price-talk', ['do' => 'open'])->assertStatus(404);
        $this->priceAsk($deal, ['do' => 'agree'], $this->denis)->assertNotFound();
        $this->priceAsk($deal, ['do' => 'open', 'price' => '899 000'])->assertSessionHasErrors('price');
        $this->priceAsk($deal, ['do' => 'open', 'price' => '1 000 000'])->assertSessionHasErrors('price');
        $this->assertSame(0, \App\Offers\PriceTalk::count());
        $this->priceAsk($deal, ['do' => 'open', 'price' => '950 000'])->assertSessionHasNoErrors();
        $this->priceAsk($deal, ['do' => 'price', 'price' => '890 000'], $this->roman)->assertSessionHasNoErrors();
        $talk = \App\Offers\PriceTalk::sole();
        // Ниже закупочной — видит админ, принять нельзя; менеджеру закупочная не названа.
        $this->actingAs($this->admin)->put(self::CRM.'/work/deals/'.$deal->id.'/money', ['talk' => $talk->id, 'seen' => 890000, 'commission' => '0'])->assertSessionHasErrors('stale');
        $chat = $talk->chat();
        $this->actingAs($this->admin)->get(self::CRM.'/work/chats/'.$chat->id)->assertOk()->assertSee('Ниже закупочной')->assertDontSee('Принять…');
        $this->actingAs($this->roman)->get(self::SITE.'/chats/'.$chat->id)->assertOk()->assertDontSee('Ниже закупочной')->assertDontSee('закупочн')->assertSee('Ждём ответа XCAR');
        $this->priceAsk($deal, ['do' => 'keep'])->assertSessionHasNoErrors();
        $fresh = $deal->fresh();
        $this->assertSame(['kept', 1000000, true], [$talk->fresh()->state, (int) $fresh->amount, $fresh->isActive()]);
        $this->assertTrue(\App\Offers\PriceTalk::allows($fresh->load('offer'), $this->admin));
    }

    /** Сделку изменили другим путём — разговор о цене окончен сам, кнопки гаснут. */
    public function test_price_talk_ends_when_deal_changes(): void
    {
        $deal = $this->priceDeal();
        $open = function () use ($deal): \App\Offers\PriceTalk {
            \App\Offers\PriceTalk::query()->delete();
            $this->priceAsk($deal->fresh(), ['do' => 'open', 'price' => '950 000'])->assertSessionHasNoErrors();

            return \App\Offers\PriceTalk::sole();
        };
        $over = function (string $why) use ($open, $deal, &$change) {
            $talk = $open();
            \Illuminate\Support\Facades\DB::beginTransaction();
            $change();
            $this->assertNull(\App\Offers\PriceTalk::liveFor($deal->fresh()), $why);
            $this->assertSame(1, \App\Offers\Actions\TalkPrice::sweep(), $why);
            $this->assertSame('void', $talk->fresh()->state, $why);
            \Illuminate\Support\Facades\DB::rollBack();
        };
        $change = fn () => $deal->fresh()->forceFill(['amount' => 990000])->save();
        $over('сумму поменяли');
        $change = fn () => $deal->fresh()->forceFill(['fee_state' => \App\Billing\FeeState::PAID])->save();
        $over('подбор оплачен');
        $change = fn () => $deal->fresh()->issuedInvoices()->where('state', \App\Billing\InvoiceState::Issued)->firstOrFail()->update(['paid' => 1000]);
        $over('часть уже заплатили');
        $change = fn () => $deal->fresh()->forceFill(['buyer_id' => $this->denis->id])->save();
        $over('другой менеджер');
        $change = fn () => \App\Offers\Reprice::create(['offer_id' => $deal->offer_id, 'from_price' => 900000, 'to_price' => 910000, 'state' => \App\Offers\Reprice::PENDING, 'source' => 'edit']);
        $over('переоценка');
        $change = fn () => app(\App\Offers\Actions\CancelDeal::class)($deal->fresh(), $this->admin);
        $over('сделку отменили');
        // Подписан договор ПРАЙМ — цена закреплена; страховой напрямую — ещё нет.
        $deal->fresh()->forceFill(['contract_signed_at' => now()])->save();
        $this->assertTrue(\App\Offers\PriceTalk::fits($deal->fresh()));
        $deal->fresh()->forceFill(['scheme' => 'prime'])->save();
        $this->assertFalse(\App\Offers\PriceTalk::fits($deal->fresh()));
    }
}
