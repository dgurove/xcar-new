<?php

namespace Tests\Feature;

use App\Http\Admin\MailController;
use App\Mail\Composer;
use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\DeclineSigningSlots;
use App\Offers\Actions\PickSigningTime;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveSigningWish;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Events\InsurerReplied;
use App\Offers\Listeners\OnInsurerReply;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Offers\Signing;
use App\Offers\SigningReply;
use App\Offers\SupplierAddress;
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
 * нет — предложите другое»). С 08.12.2026 письмо записи само не уходит — окно письма тем же шаблоном: не то время или не тому — дорого.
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

    /**
     * Письмо записи само не уходит (08.12.2026): исходящих нет, дело «Написать» — окно письма шаблоном `Signing::letterTemplate`.
     * Отправляем, как отправил бы сотрудник из окна (тот же шаблон ответом в ветку поставщика); что ушло.
     */
    private function sent(Deal $deal): Message
    {
        $offer = $deal->offer->fresh();
        $this->assertSame(0, Message::where('direction', 'out')->where('date_at', '>=', now()->subMinute())->count(), 'письмо ушло само');
        $position = $offer->position(Track::Sale);
        $this->assertSame('unsent', $position->letterStatus());
        $template = Signing::letterTemplate($deal->fresh(), $position->stage);
        $this->assertNotNull($template);
        $this->assertStringContainsString('template='.$template->id, (string) $offer->vendorLetterUrl());
        $offer->loadMissing('vendor.contacts', 'vendor.mailAccount');
        $values = MailController::placeholders($offer) + ['to' => SupplierAddress::to($offer) ?? '', 'cc' => implode(', ', SupplierAddress::cc($offer))];
        $parent = SupplierAddress::letter($offer);
        $account = SupplierAddress::account($offer, $parent);
        $composer = app(Composer::class);
        $message = $composer->create($account, $composer->replyWith($parent, $account, $template, $values), $parent, null);
        Queue::fake();

        return $message;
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

    /**
     * Менеджер называет день, время даёт Альфа (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли
     * в этот день время, потом говорим менеджеру время»).
     */
    public function test_manager_names_a_day_supplier_gives_the_time(): void
    {
        $deal = $this->deal();
        app(SaveSigningWish::class)($deal, $this->manager, ['2026-12-02']);
        $this->assertSame(['2026-12-02'], $deal->fresh()->signing_wish['days']);
        $this->assertSame('Запись на подписание', $this->stageName($deal));
        $ask = $this->sent($deal);
        $this->assertStringContainsString('есть ли свободное время для подписания договора купли-продажи в среду 02.12', $ask->text_body);
        $this->assertStringNotContainsString('Просим записать', $ask->text_body);

        // «Есть 11:00 и 14:00» — без даты и без «занято»: время на спрошенный день, менеджеру выбор.
        Carbon::setTestNow(now()->addMinutes(20));
        $free = $this->letter($deal, "Добрый день! Есть 11:00 и 14:00.\nС уважением, Фартушняк Дарья", now());
        OnInsurerReply::queue($deal->fresh(), $free);
        InsurerReplied::dispatch($deal->fresh(), $free);
        $this->assertSame('Время подписания', $this->stageName($deal));
        $this->assertSame(['2026-12-02 11:00', '2026-12-02 14:00'], $deal->fresh()->signing_slots);

        // «Подходит 14:00» — «просим записать … в 14:00».
        app(PickSigningTime::class)($deal->fresh(), $this->manager, '2026-12-02 14:00');
        $this->assertSame('Запись на подписание', $this->stageName($deal));
        $this->assertStringContainsString('02.12 в 14:00', $this->sent($deal)->text_body);

        // «Записали на 14:00» — без даты: на спрошенный день, а не на день письма.
        Carbon::setTestNow(now()->addMinutes(20));
        $this->letter($deal, 'Записали на 14:00', now());
        $reply = SigningReply::of($deal->fresh());
        $this->assertSame('booked', $reply?->kind);
        $this->assertSame('2026-12-02 14:00', $reply->at->format('Y-m-d H:i'));
    }

    /** «Ближайшая запись только на завтра» — день без часов (28.12.2026, Polo): менеджера спрашивают о дне не раньше него. */
    public function test_nearest_day_asks_manager_from_that_day(): void
    {
        $base = now();
        foreach (['Ближайшая запись на среду.' => 3, 'Ближайшая запись на четверг.' => 4, 'Сегодня записи нет, ближайшая запись в пятницу' => 5] as $text => $iso) {
            $this->assertSame($iso, SigningReply::nearestDay(mb_strtolower($text), $base)?->dayOfWeekIso, $text);
        }
        foreach (['Записали на среду', 'На завтра времени нет.', 'Ближайшая запись на пятницу: 12:00, 13:00', 'Пропуск только завтра'] as $text) {
            $this->assertNull(SigningReply::nearestDay(mb_strtolower($text), $base), $text);
        }
        $deal = $this->deal();
        app(SaveSigningWish::class)($deal, $this->manager, ['2026-12-02']);
        $this->sent($deal);
        Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-02 14:27'));
        $letter = $this->letter($deal, "Добрый день. Ближайшая запись только на завтра .\nС уважением, Фартушняк Дарья", now());
        OnInsurerReply::queue($deal->fresh(), $letter);
        InsurerReplied::dispatch($deal->fresh(), $letter);
        $this->assertSame('Время подписания', $this->stageName($deal));
        $this->assertSame('Ближайшая запись чт 03.12, какой день подойдёт?', $deal->fresh()->openRequirement?->title);
        $this->assertSame('2026-12-03', \App\Offers\Signing::workdays($deal->fresh())->first()->toDateString());
        // Новый год: 31.12–10.01 — выходные (перенос Правительства), дня в праздник не предлагаем.
        $was = now();
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00', 'Europe/Moscow'));
        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-30', '2027-01-11', '2027-01-12'],
            \App\Offers\Signing::workdays($deal->fresh())->map->toDateString()->all());
        Carbon::setTestNow($was);
        $this->assertFalse(ReplyReview::pending()->where('message_id', $letter->id)->exists());
        app(SaveSigningWish::class)($deal->fresh(), $this->manager, ['2026-12-04']);
        $this->assertSame('Запись на подписание', $this->stageName($deal));
    }

    /**
     * «Записали 03.12 в 14:00» на то время, о котором просили, — «Запись подтверждена» сама, разбора нет (01.12.2026, владелец по
     * Z691/046/01866/26: «как только подтвердили — сразу менеджеру; только если не уверены — спрашивать нас»). Другое время или без
     * времени — на разборе, шаг стоит.
     */
    public function test_booked_letter_confirms_itself_only_when_sure(): void
    {
        $deal = $this->deal();
        app(PickSigningTime::class)($deal, $this->manager, '2026-12-03 14:00');
        $this->sent($deal);

        Carbon::setTestNow(now()->addMinutes(20));
        $other = $this->letter($deal, 'Записали 03.12 в 15:00', now());
        OnInsurerReply::queue($deal->fresh(), $other);
        InsurerReplied::dispatch($deal->fresh(), $other);
        $this->assertSame('Запись на подписание', $this->stageName($deal));

        Carbon::setTestNow(now()->addMinutes(20));
        $booked = $this->letter($deal, "Добрый день. Просьба не исключать участников переписки. Записали 03.12 в 14:00\nС уважением, Фартушняк Дарья", now());
        OnInsurerReply::queue($deal->fresh(), $booked);
        InsurerReplied::dispatch($deal->fresh(), $booked);
        $this->assertSame('Подписание', $this->stageName($deal));
        $this->assertSame('2026-12-03 14:00', $deal->fresh()->signing_at->timezone('Europe/Moscow')->format('Y-m-d H:i'));
        $this->assertFalse(ReplyReview::pending()->where('message_id', $booked->id)->exists());
    }

    public function test_booked_without_time_waits_for_staff(): void
    {
        $deal = $this->deal();
        app(PickSigningTime::class)($deal, $this->manager, '2026-12-03 14:00');
        $this->sent($deal);
        Carbon::setTestNow(now()->addMinutes(20));
        $booked = $this->letter($deal, 'Записали', now());
        OnInsurerReply::queue($deal->fresh(), $booked);
        InsurerReplied::dispatch($deal->fresh(), $booked);
        $this->assertSame('Запись на подписание', $this->stageName($deal));
    }

    /** Другой адресат вместо автора письма («Реализация» вендора) — автор уходит в копию, а не за борт (01.12.2026). */
    public function test_readdress_keeps_previous_recipient_in_copy(): void
    {
        $this->deal();
        $data = app(Composer::class)->readdress(['to' => 'TkachenkoEV@alfastrah.ru', 'cc' => 'third-party@alfastrah.ru, implementation@alfastrah.ru, deal@xcar.ru'], 'implementation@alfastrah.ru');
        $this->assertSame('implementation@alfastrah.ru', $data['to']);
        $this->assertSame('third-party@alfastrah.ru, tkachenkoev@alfastrah.ru', $data['cc']);
    }

    /**
     * Город меняется до записи (11.12.2026, владелец: «выбрал дату, потом передумал — подписание в регионе»): другой город — предварительный
     * день и вопрос о нём сняты, дела нет; снова Москва, а договор готовится, — вопрос заново; после подтверждённой записи — нельзя.
     */
    public function test_city_change_before_booking_drops_or_asks_the_day(): void
    {
        $deal = $this->deal();
        (new \ReflectionProperty(\App\Park\City::class, 'moscow'))->setValue(null, null);
        $moscow = \App\Cars\Settlement::find(\App\Park\City::main()) ?? \App\Cars\Settlement::create(['name' => 'Москва', 'region_id' => 77, 'rank' => 1]);
        (new \ReflectionProperty(\App\Park\City::class, 'moscow'))->setValue(null, null);
        $region = \App\Cars\Settlement::create(['name' => 'Белгород', 'type' => 'г', 'region_code' => '31', 'rank' => 1]);
        app(EnterStage::class)($deal->offer->fresh(), $this->stage($deal->offer->vendor, 'Подготовка договора'));
        $deal = $deal->fresh();
        $this->assertNotNull($deal->signing_asked_at);
        app(SaveSigningWish::class)($deal, $this->manager, [Signing::dayKey(Signing::workdays($deal)->first())]);
        $this->assertTrue($deal->fresh()->signingCityOpen());

        app(\App\Offers\Actions\SetSigningCity::class)($deal->fresh(), $region, $this->manager);
        $deal = $deal->fresh();
        $this->assertNull($deal->signing_wish);
        $this->assertNull($deal->signing_asked_at);
        $this->assertNotSame('signing', $deal->managerTask()['kind'] ?? null);
        $this->assertSame('Подготовка договора', $this->stageName($deal));
        $this->assertStringStartsWith('Без записи', Signing::cityMeans($deal));
        // Строка города со шторкой — и у менеджера, и в CRM; дня нет.
        $this->actingAs($this->manager)->get('http://xcar.localhost/deals/'.$deal->id)->assertOk()->assertSee('Подписание: Белгород')->assertDontSee('Предварительный день');
        $this->actingAs(User::where('phone', '79000000001')->first())->get('http://crm.xcar.localhost/offers/'.$deal->offer->number)->assertOk()->assertSee('Подписание: Белгород');

        app(\App\Offers\Actions\SetSigningCity::class)($deal, $moscow, $this->manager);
        $this->assertTrue(Signing::wishDue($deal->fresh()));

        $deal->fresh()->forceFill(['signing_at' => now()->addDay()])->save();
        $this->assertFalse($deal->fresh()->signingCityOpen());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Offers\Actions\SetSigningCity::class)($deal->fresh(), $region, $this->manager);
    }
}
