<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Deal;
use App\Offers\DealScheme;
use App\Offers\Events\InsurerReplied;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Outcome;
use App\Workflow\Preset;
use App\Workflow\Presets\Route;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * «Поставщик подтвердил оплату» (18.11.2026, владелец по 2610142050: Альфа написала «Денежные средства на счету компании», а
 * сделка просила у менеджера платёжку): шаг «Оплата счёта» проходит без платёжки — кнопкой и само по письму поставщика.
 */
class SupplierPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private function onInvoice(string $claim = '5491/046/00861/26', string $stage = 'Оплата счёта'): Deal
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin ??= User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '7900000'.random_int(1000, 9999), 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование '.$claim]);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => $claim, 'floor_price' => 900000, 'asking_price' => 1100000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1150000), $this->admin, scheme: DealScheme::Insurer)->fresh();
        app(EnterStage::class)($offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', $stage)->firstOrFail());

        return $deal->fresh();
    }

    private function letter(Deal $deal, string $text): Message
    {
        $account = DB::table('mail_accounts')->where('slug', 'deal')->value('id') ?? DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $deal->offer->claim_ref, 'offer_id' => $deal->offer_id, 'last_message_at' => now()]);

        return Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now(), 'subject' => 'RE: '.$deal->offer->claim_ref, 'text_body' => $text]);
    }

    /**
     * VW Polo 0328/046/01192/26 (22.12.2026): Альфа 14.12 ждала оплату пять рабочих дней, наш срок шага — 14 дней, и менеджеру никто не
     * напомнил. Срок поставщика — из его письма; напоминание на третий рабочий день и в последний, по одному разу; дальше — задача
     * сотруднику. Ошибка молчалива: машину продадут другому, а в системе будет «срок 28.12».
     */
    public function test_supplier_term_reminds_manager_and_then_staff(): void
    {
        $this->travelTo('2026-12-14 17:55:00');
        $deal = $this->onInvoice('0328/046/01192/26');
        $offer = $deal->offer;
        $letter = $this->letter($deal, "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!!\nОплату необходимо произвести *в течении пяти рабочих\nдней. Хранение ГОТС будет производится за счет СК в течении десяти дней");
        $until = fn () => \App\Offers\SupplierInvoice::payUntil(Deal::find($deal->id));
        $this->assertNull($until(), 'счёт менеджеру не показан — срока нет');
        $pdf = $offer->addMedia(\Illuminate\Http\UploadedFile::fake()->create('schet.pdf', 20, 'application/pdf'))->withCustomProperties(['letter' => $letter->id])->toMediaCollection('papers');
        \App\Offers\SupplierInvoice::mark($pdf);
        $this->assertSame('2026-12-21', $until()->format('Y-m-d'));
        // Перевыставленный счёт без текста (0760/046/15657/26): срок — в цитате первого письма, отсчёт от нового.
        $body = $letter->text_body;
        $letter->update(['text_body' => "С уважением, Берсенева Елена\n\nFrom: XCAR <deal@xcar.ru>\nSent: Tuesday, December 8, 2026 8:11 PM\nTo: implementation <implementation@alfastrah.ru>\nSubject: RE: 0328/046/01192/26\n\n".$body]);
        $this->assertNull(\App\Offers\SupplierInvoice::term($letter->replyText()), 'в своих словах срока нет');
        $this->assertSame('2026-12-21', $until()->format('Y-m-d'));
        $letter->update(['text_body' => $body]);

        $ask = Requirement::where('deal_id', $deal->id)->whereNull('done_at')->firstOrFail();
        $own = now()->addDays(3);
        $ask->update(['remind_at' => $own]);
        $said = fn () => \App\Chats\Message::where('requirement_id', $ask->id)->where('text', 'like', 'Напоминаем про счёт%')->pluck('text')->all();
        $run = fn (string $at) => tap(null, fn () => $this->travelTo($at)) ?? count(app(\App\Offers\Actions\RemindSupplierPay::class)());

        $this->assertSame(0, $run('2026-12-16 10:05:00'), 'второй рабочий день');
        $this->assertSame(0, $run('2026-12-17 09:55:00'), 'ещё рано');
        $this->assertSame(1, $run('2026-12-17 10:05:00'), 'третий рабочий день');
        $this->assertSame(0, $run('2026-12-17 10:10:00'), 'второй раз за день — нет');
        $this->assertSame(0, $run('2026-12-18 10:05:00'));
        $this->assertSame(1, $run('2026-12-21 10:05:00'), 'последний день');
        $this->assertStringContainsString('оплату ждут до 21.12', $said()[0]);
        $this->assertStringContainsString('сегодня последний день оплаты', $said()[1]);
        $this->assertSame($own->format('c'), $ask->fresh()->remind_at->format('c'), '«Напомнить через…» менеджера цело');
        $tasks = fn () => \App\Tasks\Sources\SupplierPay::drafts([$offer->id]);
        $this->assertSame([], $tasks(), 'последний день ещё не просрочка');

        // Срок вышел: менеджеру молчим, сотруднику — задача; оплатил — нет ни того, ни другого.
        $this->assertSame(0, $run('2026-12-22 10:05:00'));
        $this->assertCount(1, $tasks());
        $this->assertStringContainsString('вышел 21.12', $tasks()[0]->title);
        \App\Tasks\Sync::only([$offer->id]);
        $this->assertSame('2026-12-22 19:00', \App\Tasks\Task::where('key', 'like', 'supplier-pay:%')->firstOrFail()->due_at->format('Y-m-d H:i'), 'срок у задачи есть — загорится красным');
        $crm = $this->actingAs($this->admin)->get('http://'.config('xcar.crm_host').'/offers/'.$offer->number)->assertOk();
        $crm->assertSee('до 21.12, срок вышел');
        $this->actingAs($deal->buyer)->get(\App\Support\Surface::Site->url('/deals/'.$deal->id))->assertOk()->assertSee('Оплату ждут');
        $ask->update(['done_at' => now(), 'answer' => ['closed_by' => 'system', 'quiet' => true]]);
        $this->assertSame([], $tasks());
    }

    public function test_supplier_term_is_read_only_when_letter_says_it(): void
    {
        $term = \App\Offers\SupplierInvoice::term(...);
        $this->assertSame([5, true], $term('Оплату необходимо произвести в течении пяти рабочих дней.'));
        $this->assertSame([10, false], $term('Просим оплатить счёт в течение 10 (десяти) календарных дней'));
        $this->assertSame([3, true], $term('Оплата в течение 3 банковских дней'));
        $this->assertNull($term('Оплата принимается только от плательщика! Хранение за счет СК в течении десяти дней'));
        $this->assertNull($term('Счёт во вложении'));
    }

    public function test_button_passes_payment_without_proof(): void
    {
        $deal = $this->onInvoice();
        $offer = $deal->offer;
        $this->assertSame('Оплата счёта', $offer->position(Track::Sale)->stage->name);
        $this->assertTrue(Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists(), 'просьба приложить платёжку');
        $exit = Outcome::where('stage_id', $offer->position(Track::Sale)->stage_id)->where('label', Route::SUPPLIER_PAID)->firstOrFail();

        $this->actingAs($this->admin)->post('http://'.config('xcar.crm_host').'/offers/'.$offer->number.'/exit/'.$exit->id)->assertSessionHasNoErrors();

        $this->assertSame('Подготовка договора', $offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name);
        $this->assertFalse(Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists(), 'платёжку больше не просим');
        $this->assertNotNull($deal->fresh()->prepaid_at, 'Альфа оплачена — можно забирать');
    }

    /**
     * Prado 8392/046/02875/26 (11.12.2026): наше письмо «паспорт для счета» шаг не узнал в момент отправки, счёт Альфы пришёл до правила
     * «счёт проходит шаг» — событие больше не повторится. Сторож `offers:supplier-steps` (`SyncSupplierStep`) пересчитывает по
     * состоянию: сначала засчитывает наше письмо, потом счёт проводит шаг; `--dry` только говорит.
     */
    public function test_supplier_steps_watcher_picks_up_missed_letter_and_invoice(): void
    {
        $deal = $this->onInvoice('8392/046/02875/26', 'Письмо с реквизитами');
        $offer = $deal->offer;
        $this->travel(10)->minutes();
        $account = DB::table('mail_accounts')->where('slug', 'deal')->value('id') ?? DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()]);
        // Наше письмо ушло, событие шаг пропустил (как 09.12: слова «паспорт» в правиле ещё не было).
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'send_state' => 'sent',
            'date_at' => now(), 'sent_at' => now(), 'subject' => 'RE: '.$offer->claim_ref, 'text_body' => 'Добрый день, паспорт для счета во вложении']);
        $position = fn () => $offer->fresh()->unsetRelation('positions')->position(Track::Sale);
        $this->assertSame('unsent', $position()->letterStatus());

        $this->artisan('offers:supplier-steps')->assertSuccessful();
        $this->assertSame('sent', $position()->letterStatus(), 'письмо шага засчитано пересчётом');

        // Счёт пришёл, событие не сработало (до выкладки правила) — сторож проводит шаг; `--dry` — только строка.
        $this->travel(10)->minutes();
        $bill = $this->letter($deal, "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!! Оплату необходимо произвести в течении пяти рабочих дней.");
        DB::table('mail_attachments')->insert(['message_id' => $bill->id, 'filename' => '20261210095544.pdf', 'mime' => 'application/pdf', 'size' => 1000,
            'is_inline' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('offers:supplier-steps --dry')->expectsOutputToContain('счёт '.$bill->id)->assertSuccessful();
        $this->assertSame('Письмо с реквизитами', $position()->stage->name);
        $this->artisan('offers:supplier-steps')->assertSuccessful();
        $this->assertSame('Оплата счёта', $position()->stage->name);
        // Напоминать о счёте больше нечего.
        $this->assertNull(\App\Offers\SupplierNudge::kindOf($position()));
    }

    /**
     * Альфа прислала счёт, а шаг «Письмо с реквизитами» висел (10.12.2026, владелец по 7805/046/01591/26: «прислали счёт — значит
     * реквизиты у них уже есть»): шаг проходит сам, на «Оплате счёта» ход наш без просьбы, пока счёт не показан менеджеру; показали —
     * просьба оплатить и ход его.
     */
    public function test_invoice_letter_passes_requisites_step_and_waits_for_showing(): void
    {
        $deal = $this->onInvoice('5491/046/00863/26', 'Письмо с реквизитами');
        $offer = $deal->offer;
        $this->assertSame('Письмо с реквизитами', $offer->position(Track::Sale)->stage->name);
        $letter = $this->letter($deal, "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!! Оплату необходимо произвести в течении пяти рабочих дней.");
        DB::table('mail_attachments')->insert(['message_id' => $letter->id, 'filename' => '2026121017313520261210173112.pdf', 'mime' => 'application/pdf', 'size' => 1000,
            'is_inline' => false, 'created_at' => now(), 'updated_at' => now()]);
        Requirement::where('deal_id', $deal->id)->update(['done_at' => now()]);

        InsurerReplied::dispatch($deal->fresh(), $letter->fresh());
        \App\Offers\Listeners\OnInsurerReply::queue($deal->fresh(), $letter->fresh());

        $position = $offer->fresh()->position(Track::Sale);
        $this->assertSame('Оплата счёта', $position->stage->name);
        $this->assertSame(\App\Workflow\WaitsFor::Us, $position->waits_for, 'счёт не показан — ход наш');
        $this->assertFalse(Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists(), '«Оплатите» без счёта не просим');
        $this->assertNotNull($position->deadline_at, 'показать счёт — наше дело со сроком');
        $this->assertTrue(\App\Offers\SupplierInvoice::awaited($deal->fresh(), collect([$letter->fresh()])));
        $this->assertFalse(\App\Offers\SupplierInvoice::awaited($deal->fresh(), collect([$this->letter($deal, 'Добрый день! ДКП во вложении.')])), 'не письмо со счётом');
        $this->assertTrue(\App\Offers\ReplyReview::pending()->where('message_id', $letter->id)->exists(), 'письмо ждёт «Показать счёт менеджеру»');

        // «Показать» из разбора: файл письма — счёт поставщика, менеджеру просьба оплатить.
        \Illuminate\Support\Facades\Storage::fake('private');
        $pdf = $offer->addMedia(\Illuminate\Http\UploadedFile::fake()->create('2026121017313520261210173112.pdf', 20, 'application/pdf'))
            ->withCustomProperties(['letter' => $letter->id])->toMediaCollection('papers');
        $photo = $offer->addMedia(\Illuminate\Http\UploadedFile::fake()->image('foto.jpg'))->withCustomProperties(['letter' => 1])->toMediaCollection('papers');
        app(\App\Offers\Actions\Disclose::class)($deal->fresh(), $this->admin, [['kind' => 'file', 'value' => $pdf->name, 'media' => $pdf->id], ['kind' => 'file', 'value' => $photo->name, 'media' => $photo->id]]);
        $this->assertTrue((bool) $pdf->fresh()->getCustomProperty(\App\Offers\SupplierInvoice::PROP));
        $this->assertFalse((bool) $photo->fresh()->getCustomProperty(\App\Offers\SupplierInvoice::PROP), 'фото из другого письма — не счёт');
        $this->assertNull($offer->fresh()->position(Track::Sale)->waits_for, 'ход менеджера');
        $this->assertTrue(Requirement::where('deal_id', $deal->id)->whereNull('done_at')->exists());
        $this->assertFalse(\App\Offers\ReplyReview::pending()->where('message_id', $letter->id)->exists());
    }

    public function test_supplier_letter_passes_payment_and_unpaid_letter_does_not(): void
    {
        $deal = $this->onInvoice('5491/046/00862/26');
        InsurerReplied::dispatch($deal, $this->letter($deal, "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!! В случае неоплаты сделка расторгается."));
        $this->assertSame('Оплата счёта', $deal->offer->fresh()->position(Track::Sale)->stage->name, 'письмо со счётом — не подтверждение');
        InsurerReplied::dispatch($deal, $this->letter($deal, "Добрый день!\nОплата не поступила."));
        $this->assertSame('Оплата счёта', $deal->offer->fresh()->position(Track::Sale)->stage->name);

        $paid = $this->letter($deal, "Добрый день! Денежные средства на счету компании, прошу подготовить и подписать с контрагентом ДКП, после чего передать поврежденное ТС.\nКонт. тел 8-918-398-86-46");
        InsurerReplied::dispatch($deal->fresh(), $paid);
        \App\Offers\Listeners\OnInsurerReply::queue($deal->fresh(), $paid);
        // На проде вход в «Подготовку договора» разбирался после того, как разборы закрыл шаг (`CloseReviews`): повторим этот порядок.
        $position = $deal->offer->fresh()->position(Track::Sale);
        app(\App\Offers\Listeners\OnInsurerReply::class)->entered(new \App\Workflow\Events\StageEntered($deal->offer->fresh(), Track::Sale, null, $position->stage,
            Outcome::where('stage_id', $position->stage_id)->first() ?? Outcome::first(), $this->admin, $deal->fresh()));
        $this->assertSame('Подготовка договора', $deal->offer->fresh()->position(Track::Sale)->stage->name);
        $this->assertNotNull($deal->fresh()->prepaid_at);
        // Письмо само прошло шаг — на разборе его нет, хоть в нём и телефон (30.11.2026: четыре таких висели в «Поставщик ответил»).
        $this->assertFalse(\App\Offers\ReplyReview::pending()->where('message_id', $paid->id)->exists());
    }
    /**
     * Объявления поставщика (03.12.2026, владелец: «„Предлагаем принять участие в оценке…“, „ГОТС поступили на реализацию…“ —
     * никогда менеджерам не показываем и даже предлагать не надо»): разбора нет, в «Показать менеджеру» ни пунктом, ни текстом.
     */
    public function test_announcement_letters_are_never_offered_to_manager(): void
    {
        $deal = $this->onInvoice('5491/046/00863/26');
        $letters = [
            $this->letter($deal, "Уважаемые партнеры, добрый день!\nПредлагаем принять участие в оценке ТС.\nЦена за Лот 819 000 р.\nМестонахождение Москва\nКонт. тел 8-918-398-86-46"),
            $this->letter($deal, "Добрый день! ГОТС поступили на реализацию. Коллеги, просьба по запросу направить актуальные фото. Подтвердить актуальность предложения необходимо до переигровки."),
        ];
        foreach ($letters as $m) {
            $this->assertTrue(\App\Offers\InsurerReplies::announces($m));
            \App\Offers\Listeners\OnInsurerReply::queue($deal->fresh(), $m);
        }
        $this->assertSame(0, \App\Offers\ReplyReview::where('deal_id', $deal->id)->count());
        $this->assertSame([], \App\Offers\Disclosures::proposals($deal->fresh(), collect($letters)));
        $this->assertSame('', \App\Offers\Disclosures::draft(collect($letters)));
        $this->actingAs($this->admin)->put('http://'.config('xcar.crm_host').'/work/deals/'.$deal->id.'/manager-view', ['text' => 'Посмотрите', 'message' => $letters[0]->id])
            ->assertNotFound();
        // Ответ по делу — как был.
        $this->assertFalse(\App\Offers\InsurerReplies::announces($this->letter($deal, "Добрый день! Счёт во вложении.")));
    }

    /**
     * Ответ из самого ящика deal@ (04.12.2026, BMW X5 2611244523: «Судом уже грозятся» висело в «Прочитать», хотя ответили через два
     * часа с телефона): исходящее синком «Отправленных», без автора и `sent_at`, закрывает разбор; наше автописьмо и пересылка — нет.
     */
    public function test_reply_from_mailbox_closes_review(): void
    {
        $deal = $this->onInvoice('5491/046/00864/26');
        $in = $this->letter($deal, 'Тут очень надо ускорить прием-передачу. Судом уже грозятся.');
        $review = \App\Offers\ReplyReview::create(['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'message_id' => $in->id, 'state' => \App\Offers\ReplyReview::PENDING]);
        $out = fn (array $extra) => Message::create($extra + ['account_id' => $in->account_id, 'thread_id' => $in->thread_id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'date_at' => now()->addMinute(), 'subject' => 'RE: '.$in->subject, 'text_body' => 'Мы ждали документы. Сегодня должны прийти и вывезем.']);
        $parsed = fn (Message $m) => \App\Mail\Events\MessageParsed::dispatch($m->fresh());

        $parsed($out(['sent_at' => now()]));
        $this->assertTrue($review->fresh()->state === \App\Offers\ReplyReview::PENDING, 'письмо, что шлёт CRM, — не ответ из ящика');
        $parsed($out(['subject' => 'Fwd: '.$in->subject]));
        $this->assertTrue($review->fresh()->state === \App\Offers\ReplyReview::PENDING, 'пересылка — не ответ');

        $parsed($out([]));
        $this->assertNotNull($review->fresh()->done_at, 'ответили из ящика — разобрано');
    }

    /**
     * «ДКП подготовлен» (01.12.2026, владелец: «зачем показывать это письмо, если менеджер уже выбрал время»): «Подготовка договора»
     * проходит сама; время назначено заранее — сразу «Запись на подписание», нет — «Время подписания». Разбора письма нет.
     */
    public function test_contract_ready_letter_passes_to_booking(): void
    {
        $text = "Добрый день!\nДКП подготовлен. Для подписания ДКП приглашаем Вас в офис по адресу: Москва, Золоторожский Вал, д.11, стр. 38 С пн-пт 9:00-18:00 СТРОГО ПО ПРЕДВАРИТЕЛЬНОЙ ЗАПИСИ!";
        foreach (['5491/046/00863/26' => true, '5491/046/00864/26' => false] as $claim => $wish) {
            $deal = $this->onInvoice($claim);
            $workflow = $deal->offer->vendor->workflow(Track::Sale)->id;
            app(EnterStage::class)($deal->offer->fresh(), Stage::where('workflow_id', $workflow)->where('name', 'Подготовка договора')->firstOrFail());
            if ($wish) {
                $deal->forceFill(['signing_wish' => ['slots' => [now()->addDays(2)->format('Y-m-d').' 14:00'], 'by' => $deal->buyer_id, 'saved_at' => now()->toIso8601String()]])->save();
            }
            $ready = $this->letter($deal, $text);
            \App\Offers\Listeners\OnInsurerReply::queue($deal->fresh(), $ready);
            InsurerReplied::dispatch($deal->fresh(), $ready);
            $this->assertSame($wish ? 'Запись на подписание' : 'Время подписания', $deal->offer->fresh()->unsetRelation('positions')->position(Track::Sale)->stage->name, $claim);
            $this->assertFalse(\App\Offers\ReplyReview::pending()->where('message_id', $ready->id)->exists(), 'письмо разобрано');
        }
    }

    /**
     * Интерес поставщику без сделки (13.12.2026, владелец: «проявили интерес Альфе, но в сделку никому не отдали»; «это подтверждение от
     * Альфы»): письмо о покупке из черновика после приёма — «Есть подтверждения», ждём; ответ — «Поставщик ответил», не «цена продажи»;
     * «Отдать» — сделка, письмо о покупке засчитано, «Поставщик согласовал» проходит само.
     */
    public function test_vendor_interest_without_deal(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Владислав Митрофанов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::firstOrCreate(['name' => 'АльфаСтрахование']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        $vendor->workflow(Track::Sale) || app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '7692/046/05298/26', 'floor_price' => 1049000, 'asking_price' => 1220000]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Выбор подтверждения')->firstOrFail());
        $offer->fresh()->forceFill(['state' => OfferState::Draft, 'intake_closed_at' => now()->subDay(), 'bids_close_at' => now()->subDay()])->save();
        $offer = $offer->fresh();
        $this->assertTrue(\App\Offers\VendorInterest::canSend($offer, $this->admin));
        $this->assertNotNull(\App\Offers\VendorInterest::letterUrl($offer));

        // Письмо о покупке ушло без сделки — интерес выражен, машина в «Есть подтверждения», не в «Без подтверждений».
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => $offer->claim_ref, 'offer_id' => $offer->id, 'last_message_at' => now()]);
        $out = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'date_at' => now()->subHour(), 'sent_at' => now()->subHour(), 'subject' => $offer->claim_ref, 'text_body' => 'Здравствуйте! Выражаем интерес в покупке Toyota Camry']);
        \App\Offers\VendorInterest::sent($offer, $out, $this->admin);
        $offer = $offer->fresh();
        $this->assertNotNull($offer->vendor_interest_at);
        $this->assertFalse(\App\Offers\VendorInterest::canSend($offer, $this->admin), 'второй раз не пишем');
        $in = fn (string $preset) => \App\Http\Admin\OfferController::scopeFor($preset, Offer::query())->whereKey($offer->id)->exists();
        $this->assertTrue($in('bids'));
        $this->assertFalse($in('done'));
        $this->assertSame(4, \App\Http\Admin\OfferController::pickGroup($offer));

        // Ответ поставщика — «Поставщик ответил», а не возврат в «Заполнить цену продажи».
        $reply = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'date_at' => now(), 'subject' => 'RE: '.$offer->claim_ref, 'text_body' => 'ГОТС поступили на реализацию. Подтвердить актуальность предложения']);
        $this->assertFalse(\App\Offers\Actions\ReviveClosed::wakes($offer, $reply));
        $this->assertTrue(\App\Offers\VendorInterest::onLetter($offer, $reply));
        $offer = $offer->fresh();
        $this->assertSame($reply->id, (int) $offer->vendor_ready_message_id);
        $this->assertSame(3, \App\Http\Admin\OfferController::pickGroup($offer));
        $this->assertNotNull($offer->intake_closed_at);

        // Отдали менеджеру — письмо о покупке засчитано, «Поставщик согласовал» прошёл сам, метки сняты.
        $deal = app(\App\Offers\Actions\Give::class)(new \App\Offers\Giving($offer, $manager, false, 1100000), $this->admin);
        $offer = $offer->fresh();
        $this->assertSame($manager->id, $deal->buyer_id);
        $this->assertSame('Согласие менеджера', $offer->position(Track::Sale)->stage->name);
        $this->assertNull($offer->vendor_interest_at);
    }
}
