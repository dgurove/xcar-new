<?php

namespace Tests\Feature;

use App\Billing\ChargeKind;
use App\Billing\Documents\PassportPdf;
use App\Billing\Jobs\ReadPassport;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\Payment;
use App\Billing\Seller;
use App\Http\Admin\MailController;
use App\Http\Cabinet\PassportScanController;
use App\Mail\Message;
use App\Notifications\DealInfoNotice;
use App\Notifications\OurTurnNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\ChangeDealScheme;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Actions\SyncDealInvoices;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Documents\PaymentProofPdf;
use App\Offers\InsurerReplies;
use App\Offers\Offer;
use App\Offers\OfferEventType;
use App\Offers\OfferState;
use App\Offers\SupplierInvoice;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Asks;
use App\Workflow\Path;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Substeps;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Альфа после «Подтвердили покупку» просит реквизиты для счёта (03.11.2026, владелец): «страховой напрямую» — данные
 * покупателя у менеджера (или админа за него), шаг проходит сам, когда они со сканом; платим мы (Р.О.С.) — сразу письмо с
 * нашими реквизитами. Ошибка молчалива: Альфа выставит счёт не на того или письмо уйдёт пустым.
 */
class AlfaRequisitesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private function deal(bool $vat): array
    {
        Storage::fake('private');
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис Трофимов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'prices_include_vat' => $vat, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000), $this->admin, 50000,
            scheme: DealScheme::forOffer($offer->fresh()), ownerPrice: 900000);
        $this->supplierTold($offer);
        $this->exit($offer, 'Поставщик согласовал');
        $this->exit($offer, 'Беру в работу');
        $this->assertSame('Подтверждение покупки', $offer->fresh()->stage()->name);

        return [$offer->fresh(), $deal->fresh()];
    }

    private function exit(Offer $offer, string $label): void
    {
        $o = $offer->fresh();
        $deal = $o->deal()->first();
        $exit = $o->stage()->exits->first(fn ($e) => $e->label === $label && $e->fits($deal));
        $this->assertNotNull($exit, 'на «'.$o->stage()->name.'» нет «'.$label.'»');
        app(TakeExit::class)($o, $exit, $exit->actor, $exit->actor === Actor::Manager ? $this->manager : $this->admin);
    }

    /**
     * Подпункты шага (`Workflow\Substeps`, 04.11.2026): в «Согласовании» пройденное — исходом, кто нажал; в «Реквизитах для
     * счёта» — сразу «Письмо с реквизитами» (18.11.2026, один шаг); покупателя нет — наше дело «Запросить реквизиты».
     */
    public function test_substeps_and_waiting_tab_name_who_and_what(): void
    {
        [$offer] = $this->deal(vat: false);
        $position = $offer->position(Track::Sale);
        $subs = Substeps::for($position, Path::journal($offer, Track::Sale), $offer->deal);
        $this->assertSame([['Поставщик согласовал', 'done'], ['Беру в работу', 'done'], ['Подтверждение покупки', 'now']],
            $subs->map(fn ($s) => [$s['name'], $s['state']])->all());
        $this->assertSame([$this->admin->id, $this->manager->id], $subs->take(2)->pluck('user_id')->all());
        // «Подтверждаем актуальность» без ответа — ещё согласование: менеджеру ни счёта, ни ссылки (11.12.2026, `Deal::awaitsSupplier`).
        $this->assertTrue($offer->deal->fresh()->awaitsSupplier());

        $this->exit($offer, 'Поставщик просит реквизиты');
        $offer = $offer->fresh();
        $this->assertFalse($offer->deal->fresh()->awaitsSupplier());
        $subs = Substeps::for($offer->position(Track::Sale), Path::journal($offer, Track::Sale), $offer->deal);
        $this->assertSame('Реквизиты для счёта', $offer->stage()->block->name);
        $this->assertSame([['Письмо с реквизитами', 'now']], $subs->map(fn ($s) => [$s['name'], $s['state']])->all());

        // Покупателя нет — менеджера попросили сами при входе (`AskBuyer::nudge`), ждём его: «Ждём менеджера», не «Запросить реквизиты».
        DealTabs::forget();
        $this->assertSame('manager', DealTabs::map()[$offer->id][0] ?? null);
        $page = $this->actingAs($this->admin)->get('http://'.Surface::Crm->host().'/offers?preset=manager')->assertOk();
        $page->assertSee('Денис Трофимов')->assertDontSee('tel:79000000002', false);
    }

    public function test_reply_asking_requisites_is_recognized(): void
    {
        $ask = new Message(['direction' => 'in', 'text_body' => "Добрый день!\nПросьба прислать реквизиты для выставления счета. Без НДС.\nС уважением, Берсенева Елена"]);
        $other = new Message(['direction' => 'in', 'text_body' => "Добрый день!\nГОТС поступили на реализацию."]);
        $this->assertTrue(InsurerReplies::asksRequisites($ask));
        $this->assertFalse(InsurerReplies::asksRequisites($other));
    }

    public function test_insurer_scheme_asks_buyer_data_then_letter_with_passport(): void
    {
        // Вход в шаг и запрос реквизитов при входе — одним моментом: с 11.12.2026 запрос отмечается в самом шаге (`payload.buyer_asked`),
        // заморозка секунды — для порядка остальных времён теста (26.11.2026).
        $this->freezeSecond();
        [$offer, $deal] = $this->deal(vat: false);
        $this->assertSame(DealScheme::Insurer, $deal->scheme);

        // С 18.11.2026 — сразу «Письмо с реквизитами»: покупателя нет — менеджера просим сами при входе (20.11.2026, `AskBuyer::nudge`),
        // дело — «Ждём реквизиты от менеджера» (11.12.2026: прежде через раз «Запросить реквизиты», хотя уже запросили), письма нет.
        $this->exit($offer, 'Поставщик просит реквизиты');
        $stage = $offer->fresh()->stage();
        $this->assertSame('Письмо с реквизитами', $stage->name);
        $this->assertSame('none', $deal->fresh()->requisitesState());
        $this->assertSame('Ждём реквизиты от менеджера', $offer->fresh()->position(Track::Sale)->todo()['title']);
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->post(Surface::Crm->url('/offers/'.$offer->number.'/ask-buyer'))->assertRedirect();
        $this->assertNotNull($deal->fresh()->buyer_asked_at);
        $this->assertSame('requisites-asked', $offer->fresh()->position(Track::Sale)->todo()['key']);
        DealTabs::forget();
        // Спросили — ждём менеджера (27.11.2026: вкладка «Ждём менеджера», подгруппа «Ждём реквизиты»).
        $this->assertSame('manager', DealTabs::map()[$offer->id][0] ?? null);

        // «Заполнить за менеджера» ведёт с `?buyer=1` — шторка выбора покупателя открыта сразу (06.11.2026: ссылка только
        // прокручивала к карточке).
        $crm = fn (string $path) => $this->actingAs($this->admin)->get(Surface::Crm->url($path))->assertOk();
        // Покупатель — в самом шаге (18.11.2026): «Запросить реквизиты» и строка покупателя.
        $crm('/offers/'.$offer->number)->assertSee('Запросить реквизиты')->assertDontSee('data-sheet-open-value', false);
        $crm('/offers/'.$offer->number.'?buyer=1')->assertSee('data-sheet-open-value', false);

        // Админ за менеджера: покупатель — сам менеджер, паспорт со сканом — шаг проходит сам, ход наш (письмо не ушло).
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'me'], $this->admin);
        $this->assertSame('Письмо с реквизитами', $offer->fresh()->stage()->name);
        // Покупатель выбран, данных нет — по той же ссылке открыта шторка данных.
        $this->assertMatchesRegularExpression('/<dialog id="deal-buyer-data-'.$deal->id.'"[^<]*data-sheet-open-value/', $crm('/offers/'.$offer->number.'?buyer=1')->getContent());
        $this->passportFor($this->manager);
        $offer = $offer->fresh();
        $this->assertSame('Письмо с реквизитами', $offer->stage()->name);
        $this->assertSame(WaitsFor::Us, $offer->position(Track::Sale)->waits_for);
        $this->assertSame('ready', $deal->fresh()->requisitesState());
        // Реквизиты внёс менеджер — сначала проверка (26.11.2026, `x-deal.buyer-check`): «Проверить и отправить реквизиты».
        $crm('/offers/'.$offer->number)->assertSee('Проверить и отправить реквизиты')->assertSee('Всё верно, отправить реквизиты');
        $this->assertNull($deal->fresh()->contract->ready_at, 'договора у «страховой напрямую» нет — «ДКП готов» не шлём');

        // В письме — реквизиты покупателя, скан — у него же (вложение черновика).
        $buyer = MailController::placeholders($offer)['buyer'];
        $this->assertStringContainsString('Денис Трофимов', $buyer);
        $this->assertStringContainsString('Паспорт: 1111 111111', $buyer);
        $this->assertTrue($deal->fresh()->supplierInvoicee()->hasPassportScans());

        // Скан — одним PDF (05.11.2026): поставщику во вложении, админу — посмотреть и скачать из «Покупателя для счёта».
        $party = $deal->fresh()->supplierInvoicee();
        $party->getMedia('passport')->each->delete();
        foreach (array_keys(Party::PASSPORT_PAGES) as $page) {
            $party->addMedia(UploadedFile::fake()->image($page.'.jpg', 400, 300))->withCustomProperties(['page' => $page, 'read' => 'done'])->toMediaCollection('passport');
        }
        $this->assertStringStartsWith('%PDF', (string) PassportPdf::render($party->fresh()));
        $this->actingAs($this->admin)->get(Surface::Crm->url('/parties/'.$party->id.'/passport.pdf'))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->exit($offer, 'Счёт от поставщика получен');
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);
    }

    /**
     * Реквизиты физлица — паспорт (10.12.2026, Prado 8392/046/02875/26): ответ Алины «паспорт для счета во вложении» шаг письма не
     * засчитал, счёт Альфы не стал счётом шага. Теперь такое письмо засчитывается само; а что не узнали — «Реквизиты уже отправлены»
     * засчитывает ушедшее письмо с его временем (`SkipLetter` `credit`), нет письма — «сообщили сами». Ответ про осмотр — не реквизиты.
     */
    public function test_passport_letter_counts_and_already_sent_button_credits_letter(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        $position = fn () => $offer->fresh()->position(Track::Sale);
        $this->assertSame('unsent', $position()->letterStatus());
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => 'Prado', 'offer_id' => $offer->id]);
        $send = function (string $text, int $ago) use ($account, $thread) {
            $m = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
                'subject' => 'Re: Prado', 'text_body' => $text, 'date_at' => now()->subMinutes($ago), 'sent_at' => now()->subMinutes($ago), 'send_state' => 'sent']);
            event(new \App\Mail\Events\MessageSent($m->fresh()));

            return $m;
        };
        $this->travel(1)->hours();

        // Про осмотр — не реквизиты: шаг ждёт, в шаге кнопка «Реквизиты уже отправлены» с вопросом про это письмо.
        $osmotr = $send('Добрый день, просим согласовать осмотр', 50);
        $this->assertSame('unsent', $position()->letterStatus());
        $this->actingAs($this->admin)->get(Surface::Crm->url('/offers/'.$offer->number))->assertOk()
            ->assertSee('Реквизиты уже отправлены')->assertSee('просим согласовать осмотр');

        // Кнопка — засчитано последнее ушедшее письмо, временем письма, ход поставщика.
        $this->actingAs($this->admin)->post(Surface::Crm->url('/offers/'.$offer->number.'/letter-skip'), ['credit' => 1])
            ->assertRedirect()->assertSessionHas('toast', fn ($t) => str_starts_with($t, 'Засчитано письмо'));
        $p = $position();
        $this->assertSame('sent', $p->letterStatus());
        $this->assertSame($osmotr->id, $p->payload['letter_id']);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($p->payload['letter_at'])->eq($osmotr->sent_at));
        $this->actingAs($this->admin)->get(Surface::Crm->url('/offers/'.$offer->number))->assertDontSee('Реквизиты уже отправлены');

        // Письмо с паспортом физлица засчитывается само.
        $p->update(['waits_for' => WaitsFor::Us, 'payload' => null]);
        $passport = $send('Добрый день, паспорт для счета во вложении', 10);
        $this->assertSame('sent', $position()->letterStatus());
        $this->assertSame($passport->id, $position()->payload['letter_id']);

        // Писем после входа в шаг нет — «сообщили сами».
        $position()->update(['waits_for' => WaitsFor::Us, 'payload' => null, 'entered_at' => now()]);
        $this->actingAs($this->admin)->post(Surface::Crm->url('/offers/'.$offer->number.'/letter-skip'), ['credit' => 1])
            ->assertSessionHas('toast', 'Отмечено: реквизиты отправили не письмом');
        $this->assertTrue($position()->payload['letter_by_hand'] ?? false);
    }

    /**
     * Засчитали письмо задним числом, а поставщик после него уже ответил (11.12.2026, Prado 8392/046/02875/26: счёт пришёл раньше,
     * чем нажали «Реквизиты уже отправлены», и напоминание два дня просило счёт): ход сразу наш, «поставщик ответил».
     */
    public function test_credit_after_supplier_reply_is_our_turn(): void
    {
        [$offer] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => 'Prado', 'offer_id' => $offer->id]);
        $this->travel(1)->hours();
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'subject' => 'Re: Prado', 'text_body' => 'Добрый день, просим согласовать осмотр', 'date_at' => now()->subMinutes(50), 'sent_at' => now()->subMinutes(50), 'send_state' => 'sent']);
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'message_id' => '<ans@alfastrah.ru>', 'subject' => 'RE: Prado', 'text_body' => 'Добрый день! Осмотр согласован на завтра', 'date_at' => now()->subMinutes(20)]);

        $this->actingAs($this->admin)->post(Surface::Crm->url('/offers/'.$offer->number.'/letter-skip'), ['credit' => 1])->assertRedirect();
        $p = $offer->fresh()->position(Track::Sale);
        $this->assertSame('replied', $p->letterStatus());
        $this->assertNull(\App\Offers\SupplierNudge::kindOf($p));
    }

    /**
     * Счёт уже пришёл, его письмо закрыли «Ответ не нужен», наше письмо шаг не узнал (11.12.2026): «Реквизиты уже отправлены» засчитывает
     * письмо, счёт сразу проводит шаг, и сотруднику говорим, где сделка.
     */
    public function test_credit_with_handled_invoice_passes_step_and_says_so(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => 'Prado', 'offer_id' => $offer->id]);
        $this->travel(1)->hours();
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'out', 'from_email' => 'deal@xcar.ru',
            'subject' => 'Re: Prado', 'text_body' => 'Добрый день, во вложении', 'date_at' => now()->subMinutes(50), 'sent_at' => now()->subMinutes(50), 'send_state' => 'sent']);
        $bill = Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'implementation@alfastrah.ru',
            'message_id' => '<bill@alfastrah.ru>', 'subject' => 'RE: Prado', 'date_at' => now()->subMinutes(20),
            'text_body' => "Добрый день!\nВнимание!!! Оплата принимается только от плательщика по счету!!! Оплату необходимо произвести в течении пяти рабочих дней."]);
        DB::table('mail_attachments')->insert(['message_id' => $bill->id, 'filename' => '20261210095544.pdf', 'mime' => 'application/pdf', 'size' => 1000,
            'is_inline' => false, 'created_at' => now(), 'updated_at' => now()]);
        // «Ответ не нужен» — после счёта.
        $offer->log(\App\Offers\OfferEventType::Note, null, ['text' => 'Ответ поставщика разобран, ждём его', 'reply_handled' => true]);

        $this->actingAs($this->admin)->post(Surface::Crm->url('/offers/'.$offer->number.'/letter-skip'), ['credit' => 1])
            ->assertRedirect()->assertSessionHas('toast', 'Счёт поставщика уже пришёл, шаг «Оплата счёта»');
        $this->assertSame('Оплата счёта', $offer->fresh()->position(Track::Sale)->stage->name);
    }

    /**
     * ФИО со скана встаёт поверх вписанного (05.11.2026: в письмо ушло «Роман Мирошников»; 07.11.2026, владелец: и другое
     * вписанное — паспорт главнее), буква OCR — по вписанному; у организации имя не трогается.
     */
    public function test_passport_name_replaces_typed_one(): void
    {
        $read = fn (Party $party, string $name) => ReadPassport::passportName($party->addMediaFromString('scan')->usingFileName('main.jpg')
            ->withCustomProperties(['page' => 'main', 'read' => 'done', 'fields' => ['name' => $name]])->toMediaCollection('passport')->fresh());

        $party = Party::create(['kind' => 'person', 'name' => 'Роман Мирошников']);
        $read($party, 'Мирошников Роман Игоревич');
        $this->assertSame('Мирошников Роман Игоревич', $party->fresh()->name);

        $typo = Party::create(['kind' => 'person', 'name' => 'Гусейн Максутов']);
        $read($typo, 'Максутов Фусейн Максутович');
        $this->assertSame('Максутов Гусейн Максутович', $typo->fresh()->name);

        $company = Party::create(['kind' => 'company', 'name' => 'ООО «Ромашка»']);
        $read($company, 'Мирошников Роман Игоревич');
        $this->assertSame('ООО «Ромашка»', $company->fresh()->name);
    }

    public function test_ros_scheme_sends_our_requisites_without_manager(): void
    {
        [$offer, $deal] = $this->deal(vat: true);
        $this->assertSame(DealScheme::Ros, $deal->scheme);
        Party::seller(Seller::Ros)->update(['name' => 'ООО «Р.О.С.»', 'inn' => '7700000000', 'kind' => 'company']);

        $this->exit($offer, 'Поставщик просит реквизиты');
        $offer = $offer->fresh();
        $this->assertSame('Письмо с реквизитами', $offer->stage()->name);
        $this->assertNull($deal->fresh()->openRequirement()->first(), 'менеджеру задачи нет');
        $buyer = MailController::placeholders($offer)['buyer'];
        $this->assertStringContainsString('Р.О.С.', $buyer);
        $this->assertStringContainsString('ИНН 7700000000', $buyer);
    }

    public function test_scheme_shows_author_and_change_rehomes_requisites_step(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        $this->assertSame('Письмо с реквизитами', $offer->fresh()->stage()->name);
        $this->assertSame('Покупатель не выбран', $deal->fresh()->requisitesGap());

        // Админ меняет схему на ПРАЙМ — кто и когда записано, шаг сразу на письмо с нашими реквизитами.
        $this->actingAs($this->admin);
        app(ChangeDealScheme::class)($deal->fresh(), DealScheme::Prime, $this->admin);
        $deal = $deal->fresh();
        $this->assertSame(DealScheme::Prime, $deal->scheme);
        $this->assertSame($this->admin->id, $deal->scheme_by);
        $this->assertSame('Письмо с реквизитами', $offer->fresh()->stage()->name);
        $this->assertNull($deal->requisitesGap(), 'реквизиты ПРАЙМ есть — письмо можно');

        // Обратно на «страховой напрямую», письмо не ушло — шаг тот же (покупатель — в самом шаге), письма без покупателя нет.
        app(ChangeDealScheme::class)($deal, DealScheme::Insurer, $this->admin);
        $offer = $offer->fresh();
        $this->assertSame('Письмо с реквизитами', $offer->stage()->name);
        $this->assertNull($offer->position(Track::Sale)->todo()['button']['letters'] ?? null);
    }

    public function test_letter_step_without_buyer_has_no_letter_button(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        // На шаг письма «страховой напрямую» без покупателя (руками «Вернуть на шаг» и т. п.) — «Ваш ход» просит заполнить.
        $letterStage = Stage::where('workflow_id', $offer->fresh()->stage()->workflow_id)->where('name', 'Письмо с реквизитами')->firstOrFail();
        app(EnterStage::class)($offer->fresh(), $letterStage, $this->admin);
        $todo = $offer->fresh()->position(Track::Sale)->todo();
        $this->assertSame('requisites', $todo['key']);
        $this->assertSame('Запросить', $todo['button']['label']);
    }

    /**
     * НДС поставщика не указан — «Принять» спрашивает «С НДС | Без НДС» (04.12.2026, владелец: «Спрашивать НДС»): без ответа не
     * принимает, ответ пишется в предложение рукой с записью в «Историю», схема по умолчанию — от ответа (Альфа с НДС — Р.О.С.).
     */
    public function test_unknown_vat_is_asked_on_accept(): void
    {
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа НДС']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $offer = $offer->fresh();
        $this->assertNull($offer->supplier_vat);
        $bid = app(PlaceBid::class)($offer, $this->manager, 1200000);

        // В окне — строка НДС без отметки (с 07.12.2026 и «Неизвестен»), кнопки неактивны; схема не отмечена: от ответа она разная.
        $this->actingAs($this->admin);
        $html = (string) $this->blade('<x-offer.give-deal :offer="$offer" :bid="$bid"/>', ['offer' => $offer, 'bid' => $bid]);
        $this->assertStringContainsString('НДС поставщика', $html);
        $this->assertSame(3, preg_match_all('/name="supplier_vat" value="(\d+|unknown)"\s*>/', $html));
        $this->assertStringContainsString('is-vat-wait', $html);
        $this->assertMatchesRegularExpression('/<button type="submit"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="(scheme|supplier_vat)"[^>]*checked/', $html);

        $url = 'http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept';
        $this->post($url, ['to' => 'deal', 'pickup' => 'us'])->assertSessionHasErrors(['supplier_vat' => 'С НДС, без НДС или неизвестен']);
        $this->assertNull($offer->fresh()->deal);
        $this->assertNull($offer->fresh()->supplier_vat);

        $this->post($url, ['to' => 'deal', 'supplier_vat' => 22, 'pickup' => 'us'])->assertSessionHasNoErrors();
        $offer = $offer->fresh();
        $this->assertSame(22, $offer->supplier_vat);
        $this->assertSame('human', $offer->supplier_vat_source);
        $this->assertTrue($offer->prices_include_vat);
        $this->assertSame(DealScheme::Ros, $offer->deal->scheme);
        $this->assertTrue($offer->events()->where('type', OfferEventType::Updated)->where('user_id', $this->admin->id)->exists());
    }

    /** Ставка известна не руками — всё равно спрашиваем, с источником и обводкой вероятного варианта (07.12.2026, владелец). */
    public function test_known_vat_still_asked_with_source(): void
    {
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа НДС']);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'supplier_vat' => 0, 'supplier_vat_source' => 'owner', 'supplier_vat_note' => 'Описание лота на Мигторге: собственник ФЛ'])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $bid = app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000);

        $this->actingAs($this->admin);
        $html = (string) $this->blade('<x-offer.give-deal :offer="$offer" :bid="$bid"/>', ['offer' => $offer->fresh(), 'bid' => $bid]);
        $this->assertStringContainsString('Описание лота на Мигторге: собственник ФЛ, значит скорее без НДС', $html);
        // Обведён вариант подсказки («без НДС»), и только он.
        $this->assertMatchesRegularExpression('/<label[^>]*\\bvat-sug\\b[^>]*>\\s*<input[^>]*name="supplier_vat"[^>]*value="0"/', $html);
        $this->assertSame(1, substr_count($html, 'vat-sug'));
        $this->assertStringContainsString('is-vat-wait', $html);

        $url = 'http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept';
        $this->post($url, ['to' => 'deal', 'pickup' => 'us'])->assertSessionHasErrors('supplier_vat');
        $this->post($url, ['to' => 'deal', 'supplier_vat' => 0, 'pickup' => 'us'])->assertSessionHasNoErrors();
        $this->assertSame('human', $offer->fresh()->supplier_vat_source);
        $this->assertNull($offer->fresh()->supplier_vat_note);
    }

    /** «Неизвестен» при угаданной ставке (08.12.2026, ревью): ставка снимается, сделка — как без НДС, а не на Р.О.С. по угаданным 22 %. */
    public function test_unknown_answer_drops_guessed_vat(): void
    {
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа НДС']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'supplier_vat' => 22, 'supplier_vat_source' => 'owner', 'supplier_vat_note' => 'Описание лота на Мигторге: собственник ЮЛ'])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $bid = app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000);

        $url = 'http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept';
        $this->actingAs($this->admin)->post($url, ['to' => 'deal', 'supplier_vat' => 'unknown', 'pickup' => 'us'])->assertSessionHasNoErrors();
        $offer = $offer->fresh();
        $this->assertNull($offer->supplier_vat);
        $this->assertNull($offer->supplier_vat_source);
        $this->assertSame(DealScheme::Insurer, $offer->deal->scheme);
    }

    /** «Неизвестен» (07.12.2026, владелец): принимается, НДС предложения не пишется, схема — по самому предложению. */
    public function test_unknown_vat_answer_accepts_without_writing_vat(): void
    {
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа НДС']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $bid = app(PlaceBid::class)($offer->fresh(), $this->manager, 1200000);

        $url = 'http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept';
        $this->actingAs($this->admin)->post($url, ['to' => 'deal', 'supplier_vat' => 'unknown', 'pickup' => 'us'])->assertSessionHasNoErrors();
        $offer = $offer->fresh();
        $this->assertNotNull($offer->deal);
        $this->assertNull($offer->supplier_vat);
        $this->assertSame(DealScheme::forOffer($offer), $offer->deal->scheme);
        $this->assertFalse($offer->events()->where('type', OfferEventType::Updated)->where('user_id', $this->admin->id)->exists());
    }

    public function test_alfa_scheme_choices_default_first_and_prime_asks_twice(): void
    {
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Денис', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа выбор']);
        $vendor->forceFill(['pay_before_pickup' => true])->save();
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1200000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        $offer = $offer->fresh();

        // Без НДС: «Напрямую» первым и по умолчанию, ПРАЙМ и Р.О.С. — в конце, ДКП собственника у Альфы нет (03.11.2026).
        $this->assertSame([DealScheme::Insurer, DealScheme::Ros, DealScheme::Prime], DealScheme::casesFor($vendor, $offer));
        $this->assertNull(DealScheme::unusual($offer, DealScheme::Insurer));
        $this->assertStringContainsString('Напрямую', DealScheme::unusual($offer, DealScheme::Prime));

        // «Принять» через ПРАЙМ — сначала «Точно?», со вторым нажатием — принято.
        $bid = app(PlaceBid::class)($offer, $this->manager, 1200000);
        $url = 'http://'.config('xcar.crm_host').'/confirmations/'.$bid->id.'/accept';
        $this->actingAs($this->admin)->post($url, ['to' => 'deal', 'supplier_vat' => 0, 'scheme' => 'prime', 'pickup' => 'us'])->assertSessionHasErrors(['scheme', 'scheme_check']);
        $this->assertNull($offer->fresh()->deal);
        $this->actingAs($this->admin)->post($url, ['to' => 'deal', 'supplier_vat' => 0, 'scheme' => 'prime', 'pickup' => 'us', 'scheme_ok' => '1'])->assertSessionHasNoErrors();
        $deal = $offer->fresh()->deal;
        $this->assertSame(DealScheme::Prime, $deal->scheme);
        $this->assertSame($this->admin->id, $deal->scheme_by);
    }

    public function test_supplier_may_invoice_right_away(): void
    {
        [$offer] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик сразу выставил счёт');
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);
    }

    /**
     * Счёт поставщика — менеджеру, а не мимо него (10.11.2026, 0790/046/11079/26: «Счёт от поставщика получен» перевёл сделку на
     * «Оплатить страховой», а счёт лежал в «Разобрать ответ»): голой кнопкой шаг не пройти; шторкой — счёт открыт менеджеру
     * «Счётом поставщика от …» и стоит у него на шаге оплаты, а в CRM без него — «Менеджер не видит счёт поставщика».
     */
    public function test_supplier_invoice_goes_to_manager_with_step(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $exit = $offer->stage()->exits->first(fn ($e) => $e->label === 'Поставщик сразу выставил счёт' && $e->fits($deal));
        $this->assertTrue(SupplierInvoice::needs($deal, $exit));
        $crm = fn (string $path) => Surface::Crm->url($path);

        $this->actingAs($this->admin)->post($crm('/offers/'.$offer->number.'/exit/'.$exit->id))->assertSessionHasErrors('exit');
        $this->assertSame('Подтверждение покупки', $offer->fresh()->stage()->name);

        $pdf = $offer->addMedia(UploadedFile::fake()->create('20261109174014.pdf', 20, 'application/pdf'))
            ->withCustomProperties(['letter' => 1])->toMediaCollection('papers');
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/supplier-invoice'), ['media' => $pdf->id, 'exit' => $exit->id, 'text' => 'Только от плательщика'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);
        $pdf->refresh();
        $this->assertTrue((bool) $pdf->getCustomProperty('managers'));
        $this->assertStringStartsWith('Счёт поставщика от ', $pdf->name);
        // Слова админа, вопрос шага оплаты и сам счёт — одним сообщением (17.11.2026 счёт не дублировали; 11.12.2026 — и вопрос не отдельно).
        Notification::assertNotSentTo($this->manager, DealInfoNotice::class);
        $chat = \App\Chats\Chat::where('offer_id', $offer->id)->where('user_id', $this->manager->id)->firstOrFail();
        $said = $chat->messages()->where('text', 'like', '%Только от плательщика%')->firstOrFail();
        $this->assertStringStartsWith('Привет, пришёл счёт от страховой', $said->text);
        $this->assertNotNull($said->requirement_id);
        $this->assertSame(1, $said->files()->count());
        $this->assertSame(1, $chat->messages()->where('requirement_id', $said->requirement_id)->count());

        $this->actingAs($this->manager)->get(Surface::Site->url('/deals/'.$deal->id))->assertOk()->assertSee('Счёт поставщика')->assertSee('от '.$pdf->created_at->timezone('Europe/Moscow')->format('d.m'))->assertSee('Только от плательщика');
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertOk()->assertSee('видит '.$this->manager->name)->assertDontSee('менеджер не видит');
        $pdf->forgetCustomProperty(SupplierInvoice::PROP)->save();
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('менеджер не видит');
    }

    /**
     * Документ об оплате за менеджера (10.11.2026, X6 0790/046/09068/26: покупатель заплатил в кассе Альфы, менеджер прислал два
     * фото чека в чат): админ прикладывает их на шаге оплаты — шаг пройден за менеджера, страховой — один PDF из двух листов.
     */
    public function test_admin_attaches_payment_proof_and_letter_gets_one_pdf(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $crm = fn (string $path) => Surface::Crm->url($path);
        $exit = $offer->stage()->exits->first(fn ($e) => $e->label === 'Поставщик сразу выставил счёт' && $e->fits($deal));
        $pdf = $offer->addMedia(UploadedFile::fake()->create('schet.pdf', 20, 'application/pdf'))->withCustomProperties(['letter' => 1])->toMediaCollection('papers');
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/supplier-invoice'), ['media' => $pdf->id, 'exit' => $exit->id])->assertSessionHasNoErrors();
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);

        // Без файла — нельзя.
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/payment-proof'), ['pass' => 1])->assertSessionHasErrors('payment_proof');
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Приложить документ об оплате за менеджера');
        // С 25.11.2026 у Альфы без города подписания документ об оплате не принимается (`Deal::signingCityGap`).
        if ($deal->fresh()->signingCityGap($offer->fresh()->stage())) {
            $deal->forceFill(['signing_settlement_id' => \App\Park\City::main() ?? \App\Cars\Settlement::query()->value('id')])->save();
        }

        $files = [UploadedFile::fake()->image('chek-1.jpg', 600, 900), UploadedFile::fake()->image('chek-2.jpg', 640, 960)];
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/payment-proof'), ['files' => $files, 'pass' => 1])->assertSessionHasNoErrors();
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $deal = $deal->fresh();
        $this->assertCount(2, PaymentProofPdf::files($deal));
        $this->assertSame('Оплатил, документ приложен', PaymentProofPdf::requirement($deal)->answer['exit']);

        // Снимки легли PDF (16.11.2026); склеивает их `pdfunite` — он есть в образе, на машине разработки его может не быть.
        $this->assertSame(['application/pdf', 'application/pdf'], PaymentProofPdf::files($deal)->pluck('mime_type')->all());
        if (! (new ExecutableFinder)->find('pdfunite')) {
            return;
        }
        $doc = PaymentProofPdf::render($deal);
        $this->assertStringStartsWith('%PDF', $doc);
        $this->assertSame(2, preg_match_all('#/Type\s*/Page[^s]#', $doc));
        $this->actingAs($this->admin)->get($crm('/work/deals/'.$deal->id.'/payment-proof.pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Письмо шага — с одним PDF вместо россыпи снимков; кнопка шага — «Отправить страховой».
        DB::table('mail_accounts')->insert(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers', 'is_active' => true,
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $stage = $offer->fresh()->stage();
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Отправить страховой')->assertSee('Документ об оплате')->assertSee('PDF для страховой');
        $this->actingAs($this->admin)->withHeaders(['Turbo-Frame' => 'letters-frame'])->get($crm('/work/mail/new?offer='.$offer->number.'&template='.$stage->template_id))->assertOk()
            ->assertSee(PaymentProofPdf::fileName($deal))->assertDontSee('chek-1')->assertSee('Документ об оплате во вложении');
    }

    /** Сделка на «Оплате счёта» со счётом поставщика и счётом ПРАЙМ за подбор, отправленным менеджеру. */
    private function payStep(): array
    {
        [$offer, $deal] = $this->deal(vat: false);
        $exit = $offer->stage()->exits->first(fn ($e) => $e->label === 'Поставщик сразу выставил счёт' && $e->fits($deal));
        $pdf = $offer->addMedia(UploadedFile::fake()->create('schet.pdf', 20, 'application/pdf'))->withCustomProperties(['letter' => 1])->toMediaCollection('papers');
        $this->actingAs($this->admin)->post(Surface::Crm->url('/work/deals/'.$deal->id.'/supplier-invoice'), ['media' => $pdf->id, 'exit' => $exit->id])->assertSessionHasNoErrors();
        $deal = $deal->fresh();
        $prime = $deal->issuedInvoices()->where('kind', ChargeKind::Selection)->first();
        $this->assertNotNull($prime, 'нет счёта ПРАЙМ за подбор');
        $this->sendToManager($deal);
        // Город подписания — до документа об оплате (25.11.2026, `Deal::needsSigningCity`).
        $deal->forceFill(['signing_settlement_id' => \App\Cars\Settlement::create(['name' => 'Белгород', 'type' => 'г', 'region_code' => '31', 'rank' => 1])->id])->save();

        return [$offer->fresh(), $deal->fresh(), $prime->fresh()];
    }

    /**
     * «Приложить чек» у менеджера (16.11.2026, вариант Б, 2611134025): две оплаты — шторка «За что?»; ПРАЙМ — сообщение об оплате
     * счёта с чеком, шаг ждёт чек поставщику; поставщику — PDF, шаг пройден.
     */
    public function test_manager_receipt_goes_where_he_says(): void
    {
        [$offer, $deal, $prime] = $this->payStep();
        $page = $this->actingAs($this->manager)->get(Surface::Site->url('/deals/'.$deal->id))->assertOk();
        // Комиссия ПРАЙМ — ссылкой или наличными (18.11.2026): чека перевода к ней нет, чек — только поставщику, вопроса «За что» нет.
        // С 18.11.2026 — одна лаймовая «Приложить платёжку» поставщику в блоке денег (`cabinet.deals.receipt-card`); «Приложить
        // чек» и вопроса «За что» больше нет.
        $page->assertSee('Приложить документ об оплате')->assertDontSee('За что этот чек?')->assertDontSee('Приложить чек');
        $this->actingAs($this->manager)->post(Surface::Site->url('/deals/'.$deal->id.'/receipt'), ['file' => UploadedFile::fake()->image('chek-2.jpg', 500, 800), 'for' => 'supplier'])->assertRedirect();
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $this->assertSame(['application/pdf'], PaymentProofPdf::files($deal->fresh())->pluck('mime_type')->all());
    }

    /** «Это за другое» (16.11.2026): чек поставщику, приложенный к ПРАЙМ, — в платёжку поставщику и обратно. */
    public function test_staff_moves_receipt_between_supplier_and_prime(): void
    {
        [$offer, $deal, $prime] = $this->payStep();
        $crm = fn (string $path) => Surface::Crm->url($path);
        $this->actingAs($this->manager)->post(Surface::Site->url('/deals/'.$deal->id.'/receipt'), ['file' => UploadedFile::fake()->image('alfa.jpg', 500, 800), 'for' => 'invoice:'.$prime->id])->assertRedirect();
        $claim = $prime->fresh()->claims()->sole();

        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Это за другое')->assertSee('ждём выписку')->assertDontSee('>Поступила<', false);
        $this->actingAs($this->admin)->post($crm('/work/payments/'.$claim->id.'/to-supplier'))->assertSessionHasNoErrors();
        $this->assertNull(Payment::find($claim->id));
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $deal = $deal->fresh();
        $this->assertSame(['application/pdf'], PaymentProofPdf::files($deal)->pluck('mime_type')->all());
        $this->assertSame('staff', PaymentProofPdf::requirement($deal)->answer['closed_by']);

        // Обратно: платёжка поставщику — чек ПРАЙМ, шаг снова «Оплата счёта» и ждёт чек поставщику.
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Перенести в оплату ООО');
        $this->actingAs($this->admin)->post($crm('/work/deals/'.$deal->id.'/payment-proof/to-invoice'))->assertSessionHasNoErrors();
        $this->assertSame('Оплата счёта', $offer->fresh()->stage()->name);
        $back = $prime->fresh()->claims()->sole();
        $this->assertSame('application/pdf', $back->slip()->mime_type);
        $this->assertSame([], PaymentProofPdf::files($deal->fresh())->all());
        $this->assertNotNull($deal->fresh()->openRequirement);
    }

    /** «Чьи реквизиты» → покупатель (12.12.2026): «Напрямую», НДС не снимается (напрямую с НДС — норма), схема железно. */
    public function test_requisites_choice_buyer_keeps_vat(): void
    {
        [$offer, $deal] = $this->payStep();
        // Покупатель — организация с реквизитами (паспорт ей не нужен).
        $buyer = User::create(['name' => 'ООО «Ромашка»', 'roles' => [Role::Buyer], 'manager_id' => $this->manager->id, 'approved_at' => now()]);
        Party::forUser($buyer)->forceFill(['kind' => \App\Billing\PartyKind::Company, 'name' => 'ООО «Ромашка»', 'inn' => '7701234567', 'kpp' => '770101001',
            'legal_address' => 'Москва, ул. Тверская, 1', 'director' => 'Иванов И. И.'])->save();
        DealContract::for($deal->fresh())->forceFill(['buyer_user_id' => $buyer->id])->save();
        $deal->forceFill(['scheme' => \App\Offers\DealScheme::Ros])->save();
        $offer->forceFill(['supplier_vat' => 22, 'prices_include_vat' => true, 'supplier_vat_source' => 'human', 'supplier_vat_at' => now()])->saveQuietly();
        // Реквизиты покупателя не проверены — выбор ведёт на страницу машины с открытой проверкой, письмо — из неё.
        $this->actingAs($this->admin)->post(Surface::Crm->url('/work/deals/'.$deal->id.'/requisites'), ['who' => 'buyer'])->assertSessionHasNoErrors()
            ->assertRedirect('/offers/'.$offer->number)->assertSessionHasInput('_sheet', 'buyer-check-'.$deal->id.'-letter')->assertSessionMissing('letters');
        $deal = $deal->fresh();
        $this->assertSame(\App\Offers\DealScheme::Insurer, $deal->schemeOf());
        $this->assertNotNull($deal->scheme_fixed_at);
        $this->assertSame(22, (int) $offer->fresh()->supplier_vat);
    }

    /**
     * Чек к счёту Р.О.С. за ТС, а деньги ушли Альфе (12.12.2026, ГАЗ 2824NE): красным у «Поступила», «Это оплата поставщику» — схема
     * «Напрямую», счёт Р.О.С. гаснет, чек — документом об оплате поставщику, шаг пройден.
     */
    public function test_receipt_paid_to_supplier_moves_ros_deal_to_direct(): void
    {
        [$offer, $deal, $prime] = $this->payStep();
        $crm = fn (string $path) => Surface::Crm->url($path);
        // Принята через Р.О.С. (как ГАЗ: «С НДС» при принятии), шаг оплаты тот же.
        $this->assertNotNull($deal->openRequirement, 'шаг оплаты ждёт чек');
        $deal->forceFill(['scheme' => \App\Offers\DealScheme::Ros])->save();
        $deal = $deal->fresh();
        $sale = app(\App\Billing\Actions\IssueInvoice::class)(\App\Billing\Party::forUser($deal->buyer), $this->admin, 'issued', ChargeKind::Sale, null,
            lines: [['title' => 'ТС', 'qty' => 1, 'unit' => 'pc', 'price' => 900000.0, 'kind' => ChargeKind::Sale->value]], dealId: $deal->id, offerId: $deal->offer_id, seller: \App\Billing\Seller::Ros);
        $claim = app(\App\Billing\Actions\ClaimPayment::class)($sale, $this->admin, 900000, now(), UploadedFile::fake()->createWithContent('chek.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"));
        $claim->forceFill(['payee_alert' => 'Получатель по чеку АО "АльфаСтрахование"', 'payee_inn' => '7713056834'])->save();
        // Кнопка — только когда получатель именно поставщик (ИНН его карточки); пока карточки нет — только красная строка.
        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Получатель по чеку')->assertDontSee('Это оплата поставщику');
        $vendor = $offer->vendor;
        $vendor->forceFill(['party_id' => \App\Billing\Party::create(['kind' => \App\Billing\PartyKind::Company, 'name' => 'АО «АльфаСтрахование»', 'inn' => '7713056834'])->id])->save();

        $this->actingAs($this->admin)->followingRedirects()->get($crm('/work/deals/'.$deal->id))->assertSee('Это оплата поставщику');
        $this->actingAs($this->admin)->post($crm('/work/payments/'.$claim->id.'/to-supplier'))->assertSessionHasNoErrors();
        $this->assertNull(Payment::find($claim->id));
        $this->assertSame(\App\Offers\DealScheme::Insurer, $deal->fresh()->schemeOf());
        $this->assertSame(\App\Billing\InvoiceState::Void, $sale->fresh()->state);
        $this->assertSame('Подтверждение оплаты', $offer->fresh()->stage()->name);
        $this->assertSame(['application/pdf'], PaymentProofPdf::files($deal->fresh())->pluck('mime_type')->all());
    }

    /**
     * Покупатель-физлицо платит со своего ИП (06.11.2026, 0760/046/14575/26): поставщику — реквизиты ИП и PDF со сканом
     * паспорта. Смена вида не стирает внесённое: паспорт физлица остаётся у ИП; ИП без банка не сохраняется.
     */
    public function test_buyer_paying_from_own_ip_keeps_passport_and_sends_ip_requisites(): void
    {
        [$offer, $deal] = $this->deal(vat: false);
        $this->exit($offer, 'Поставщик просит реквизиты');
        $buyer = User::create(['name' => 'Тагир Гамидов', 'roles' => [Role::Buyer], 'manager_id' => $this->manager->id, 'approved_at' => now()]);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => (string) $buyer->id], $this->admin);
        $put = fn (array $data) => $this->actingAs($this->admin)->from(Surface::Crm->url('/offers/'.$offer->number))
            ->put(Surface::Crm->url('/work/deals/'.$deal->id.'/contract'), ['buyer' => $data]);

        $put(['kind' => 'person', 'name' => 'Гамидов Тагир Гасинович', 'birth_at' => '1995-08-17', 'passport' => '82 15 693772',
            'passport_issued' => 'ТП УФМС России по Респ. Дагестан', 'passport_issued_at' => '2015-09-02', 'reg_address' => 'Московская обл., г. Химки'])->assertSessionHasNoErrors();
        $ip = ['kind' => 'ip', 'name' => 'Гамидов Тагир Гасинович', 'inn' => '052601687270', 'ogrn' => '325508100342772', 'legal_address' => ''];
        $put($ip)->assertSessionHasErrors(['buyer.account', 'buyer.bik', 'buyer.bank_name']);
        $put($ip + ['account' => '4080 2810 6000 0844 2681', 'bank_name' => 'АО «ТБанк»', 'bik' => '044525974', 'corr_account' => '30101810145250000974'])->assertSessionHasNoErrors();

        $party = $buyer->fresh()->party;
        $this->assertSame(PartyKind::Entrepreneur, $party->kind);
        $this->assertSame(['82 15 693772', 'Московская обл., г. Химки', '40802810600008442681'], [$party->passport, $party->legal_address, $party->account], 'паспорт на месте, адрес ИП — прописка');
        $this->assertSame('Нет скана паспорта покупателя', $deal->fresh()->requisitesGap());

        foreach (array_keys(Party::PASSPORT_PAGES) as $page) {
            $party->addMedia(UploadedFile::fake()->image($page.'.jpg', 400, 300))->withCustomProperties(['page' => $page, 'read' => 'done'])->toMediaCollection('passport');
        }
        PassportScanController::resyncFor($buyer->fresh(), $this->admin, app(SyncDealInvoices::class));
        $this->assertNull($deal->fresh()->requisitesGap());
        $this->assertSame('Письмо с реквизитами', $offer->fresh()->stage()->name);

        $text = MailController::placeholders($offer->fresh())['buyer'];
        foreach (['Индивидуальный предприниматель Гамидов Тагир Гасинович', 'ИНН 052601687270', 'ОГРНИП 325508100342772', 'Расчётный счёт: 40802810600008442681', 'БИК: 044525974'] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertStringNotContainsString('Паспорт:', $text);
        $this->assertTrue($party->fresh()->needsPassportScan(), 'скан ИП идёт поставщику PDF');

        // Обратно в физлицо — паспорт тот же, ИНН и банк ИП в базе остались.
        $put(['kind' => 'person', 'name' => 'Гамидов Тагир Гасинович', 'passport' => '82 15 693772'])->assertSessionHasNoErrors();
        $this->assertSame([PartyKind::Person, '052601687270', '1995-08-17'], [$party->fresh()->kind, $party->fresh()->inn, $party->fresh()->birth_at->toDateString()]);
    }
}
