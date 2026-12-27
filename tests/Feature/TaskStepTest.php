<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Mail\Thread;
use App\Notifications\StalledStepNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\NudgeSignedContract;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\ReplyReview;
use App\Offers\TabIndex;
use App\Tasks\Counts;
use App\Tasks\Kind;
use App\Tasks\Sync;
use App\Tasks\Task;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\RemindStalled;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Задача и «Ход сделки» говорят одно (22.12.2026, `Workflow\Now`; владелец: «задача — отправить договор, а в ходе сделки левая херня»).
 * Ошибки молчаливые: задача раньше срока, письмо, которое негде закрыть, отложенная, что не вернулась.
 */
class TaskStepTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Offer $offer;

    /** Договор — после вывоза: на «Забрать автомобиль» дела нет, на оплате — есть. Бланк прямой сделки не отправляем никогда. */
    public function test_contract_waits_for_pickup(): void
    {
        $deal = $this->deal();
        $this->enter('Забрать автомобиль');
        $this->assertNull($this->todo($deal), 'машину не забрали — договор рано');

        $this->enter('Оплата счёта');
        $this->assertSame('contract:unpaid', $deal->fresh()->paperTodo()['key'] ?? null);

        $deal->fresh()->forceFill(['scheme' => DealScheme::OwnerDkp])->save();
        $this->assertTrue(DealContract::for($deal->fresh())->blank());
        $this->assertNull($deal->fresh()->paperTodo(), 'бланк открыт менеджеру сам');
    }

    /** Письмо поставщика — своим шагом с «Прочитано», этап ждёт следом; прочитали — задача закрыта, шаг снова обычный. */
    public function test_supplier_letter_is_a_step(): void
    {
        $deal = $this->deal();
        $this->enter('Оплата счёта');
        $letter = $this->letter($deal, 'Всем привет! А это вывезли?');
        ReplyReview::create(['deal_id' => $deal->id, 'offer_id' => $deal->offer_id, 'message_id' => $letter->id, 'state' => ReplyReview::PENDING]);
        $this->sync();
        $this->assertSame(['deal:'.$deal->offer_id.':reply:pickup'], Task::open()->staff()->where('offer_id', $deal->offer_id)->pluck('key')->all(), 'по машине одна задача');

        $this->window()->assertOk()->assertSee('data-now="reply:pickup"', false)->assertSee('А это вывезли?')
            ->assertSee('/work/deals/'.$deal->id.'/reviews/done?read=1', false);

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reviews/done?read=1')->assertRedirect();
        $this->sync();
        $this->assertFalse(Task::open()->where('kind', Kind::Reply)->exists());
        $this->window()->assertSee('data-now="verify"', false)->assertDontSee('data-now="reply:pickup"', false);
    }

    /** «Прочитано» у ответа на письмо шага — снова ждём поставщика, а не «Прочитать» по кругу. */
    public function test_read_reply_to_step_letter_waits_again(): void
    {
        $deal = $this->deal();
        $this->enter('Документы поставщику');
        $position = $deal->fresh()->offer->position(Track::Sale);
        $position->update(['waits_for' => 'us', 'payload' => ['letter_at' => now()->subDay()->toIso8601String(), 'reply_at' => now()->toIso8601String()]]);
        $this->assertSame('replied', $position->fresh()->letterStatus());

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reviews/done?read=1')->assertRedirect();
        $this->assertSame('sent', $position->fresh()->letterStatus());
    }

    /** Блок «Оплата» шёл неделю, а чек отправлять — с этой минуты: задача не просрочена; письмо ушло — её нет сразу, у шага — ни срока, ни аватара. */
    public function test_step_task_is_not_born_overdue_and_closes_with_the_letter(): void
    {
        $deal = $this->deal();
        $this->enter('Документы поставщику');
        $position = $deal->fresh()->offer->position(Track::Sale);
        $position->update(['waits_for' => 'us', 'block_entered_at' => now()->subWeek(), 'entered_at' => now()]);
        $this->sync();
        $task = Task::open()->staff()->where('offer_id', $deal->offer_id)->sole();
        $this->assertSame(Kind::Docs, $task->kind);
        $this->assertTrue($task->due_at->isFuture(), 'не просрочена с первой минуты');
        $this->window()->assertSee('data-now="'.\App\Workflow\Now::todoOf($task).'"', false)->assertSee('task-owner', false);

        // Раскладка ещё не пересчитана, а письмо ушло: шаг задаче не верит.
        $position->fresh()->update(['waits_for' => null, 'payload' => ['letter_at' => now()->toIso8601String(), 'letter_id' => 1]]);
        $this->assertNull($task->fresh()->done_at);
        $this->window()->assertDontSee('data-now=', false)->assertDontSee('class="task-owner"', false);
    }

    /** Письмо шага ушло очередью — задача закрыта тем же событием, а не общим пересчётом. */
    public function test_sent_letter_closes_task_at_once(): void
    {
        $deal = $this->deal();
        $this->enter('Документы поставщику');
        $deal->fresh()->offer->position(Track::Sale)->update(['waits_for' => 'us']);
        $this->sync();
        $task = Task::open()->staff()->where('offer_id', $deal->offer_id)->sole();
        $letter = $this->letter($deal, 'Документы во вложении');
        $letter->forceFill(['direction' => 'out', 'from_email' => 'deal@xcar.ru', 'sent_at' => now()])->save();
        \App\Mail\Events\MessageSent::dispatch($letter->fresh());
        $this->assertNotNull($task->fresh()->done_at);
    }

    /** «Подтверждение оплаты» — ждём поставщика, деньги шли ему: ни «найти в выписке», ни «ещё не продана». «Проверка оплаты» — наша. */
    public function test_supplier_confirmation_is_not_our_check(): void
    {
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $stage = fn (Vendor $v, string $name) => Stage::where('workflow_id', $v->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
        $this->assertTrue($stage($vendor, 'Подтверждение оплаты')->isPayCheck());
        $this->assertFalse($stage($vendor, 'Подтверждение оплаты')->isOurPayCheck());
        $this->deal();
        $this->assertTrue($stage($this->offer->vendor, 'Проверка оплаты')->isOurPayCheck());
    }

    /** Подписанный договор: напоминаем раз в неделю одним сообщением на человека; приложен — у менеджера дела нет, проверяем мы. */
    public function test_signed_contract_is_reminded_weekly(): void
    {
        $this->travelTo(now('Europe/Moscow')->setTime(12, 0));
        $deal = $this->deal();
        $deal->forceFill(['paid_in_at' => now(), 'dates_by_hand' => ['paid_in_at']])->save();
        $this->enter('Подписанный договор');
        $position = $deal->fresh()->offer->position(Track::Sale);
        $this->assertSame('Приложить договор', $deal->fresh()->managerTask()['title']);
        $remind = fn () => app(RemindStalled::class)();
        $count = fn () => Notification::sent($deal->buyer, StalledStepNotice::class)->count();

        $this->travel(6)->days();
        $remind();
        $this->assertSame(0, $count(), 'шесть дней — рано');
        $this->travel(1)->days();
        $remind();
        $remind();
        $this->assertSame(1, $count(), 'раз в неделю, повторный проход молчит');
        $this->assertSame('Приложить договор', RemindStalled::ask($position->fresh(), $deal->fresh()));

        // Напомнили руками — неделя заново.
        $this->travel(5)->days();
        NudgeSignedContract::run($deal->fresh(), $this->admin);
        $this->travel(3)->days();
        $remind();
        $this->assertSame(1, $count());

        $deal->fresh()->addMediaFromString('подпись')->usingFileName('dkp.pdf')->toMediaCollection('signed_contract');
        $this->assertNull($deal->fresh()->managerTask());
        $this->assertSame('contract:check', $deal->fresh()->paperTodo()['key'] ?? null);
        $this->travel(10)->days();
        $remind();
        $this->assertSame(1, $count(), 'приложен — не напоминаем');
    }

    /** «Отложить»: из счётчика и стопки — до срока; сверка её не трогает; в срок — снова громкая, на сегодня, а не «просрочено 19 дней». */
    public function test_snoozed_task_comes_back(): void
    {
        $deal = $this->deal();
        $this->enter('Оплата счёта');
        $this->sync();
        $task = Task::open()->staff()->where('offer_id', $deal->offer_id)->sole();
        $who = $task->users()->first();
        $task->forceFill(['due_at' => now()->subDays(19)])->save();
        $before = $this->loud($who);

        $this->actingAs($who)->post('http://crm.xcar.localhost/tasks/'.$task->id.'/snooze', ['when' => 'd3'])->assertSessionHasErrors('why');
        $this->actingAs($who)->post('http://crm.xcar.localhost/tasks/'.$task->id.'/snooze', ['when' => 'd3', 'why' => 'Машина в залоге'])->assertSessionHasNoErrors();
        $this->assertTrue($task->fresh()->snoozed());
        $this->assertSame($before - 1, $this->loud($who));
        $this->sync();
        $this->assertTrue($task->fresh()->snoozed(), 'сверка не будит');
        $this->actingAs($who)->get('http://crm.xcar.localhost/?view=mine')->assertOk()->assertSee('Отложено');

        $this->travel(4)->days();
        $this->sync();
        $this->assertFalse($task->fresh()->snoozed());
        $this->assertNull($task->fresh()->done_at);
        $this->assertSame($before, $this->loud($who));
        $this->assertLessThan(2, $task->fresh()->due_at->diffInDays(now()), 'вернулась свежей');
    }

    /** Акт вывоза (27.12.2026, владелец: «задачей только если акт нам прислали»): бланк и акт с покупателем — не он. */
    public function test_pickup_act_is_a_task_only_when_received(): void
    {
        $deal = $this->deal();
        $this->offer->vendor->update(['pickup_letters' => true]);
        $trip = \App\Logistics\Transport::create(['car_id' => $this->offer->car_id, 'origin' => 'sale', 'kind' => 'pickup', 'state' => 'delivered']);
        $trip->forceFill(['picked_at' => now()->subDays(3)])->save();
        $file = fn (string $name) => $this->offer->fresh()->car->addMediaFromString('%PDF-1.4 '.$name)->usingFileName($name)->usingName(pathinfo($name, PATHINFO_FILENAME))->toMediaCollection('papers');
        $due = fn () => \App\Logistics\PickupLetters::due($this->offer->fresh())['kind'] ?? null;
        $file('Акт-приема-передачи-736854-26.docx');
        $file('Дк-и-акт-Прайм-Корабельников-Shacman-1050000.pdf');
        $file('Акт-осмотра.pdf');
        $this->assertNull($due());
        $this->assertNotNull(\App\Logistics\PickupLetters::waitsAct($this->offer->fresh()));
        $this->assertNotSame('letter-pickup:act', $this->todo($deal)['key'] ?? null);
        // Акт пришёл с чужим названием — отправить или отметить можно руками со страницы машины.
        $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers/'.$this->offer->fresh()->number)->assertOk()->assertSee('Ждём акт вывоза')->assertSee('Сообщили сами');

        $file('Дк-и-акт-Прайм-совком-Shacman-944000.pdf');
        $this->assertSame('act', $due());
        $this->assertNull(\App\Logistics\PickupLetters::waitsAct($this->offer->fresh()));
        $this->assertCount(1, \App\Logistics\PickupLetters::dueTransportIds('act'));
        // «Забрал» нажали назавтра после акта — он тот же.
        $trip->fresh()->forceFill(['picked_at' => now()->addDay()])->save();
        $this->assertSame('act', $due());
        $names = \App\Logistics\PickupLetters::files($this->offer->fresh(), \App\Mail\Template::where('attach', \App\Mail\Template::PICKUP_ACT)->firstOrFail())->pluck('file_name')->all();
        $this->assertSame(['Дк-и-акт-Прайм-совком-Shacman-944000.pdf'], array_values(array_filter($names, fn ($n) => ! str_contains($n, 'осмотра'))));
    }

    /** Письма по теме (27.12.2026, `LetterTopic`): кому задача, «и ещё», «Прочитано» не закрывает чужую просьбу, тему можно поправить. */
    public function test_letter_topic_picks_owner_and_keeps_other_requests(): void
    {
        $deal = $this->deal();
        $liza = User::create(['name' => 'Лиза', 'phone' => '79000000009', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        \App\Tasks\TaskOwner::updateOrCreate(['kind' => Kind::LetterPickup->value, 'vendor_id' => null], ['user_ids' => [$liza->id]]);
        $queue = fn (string $text, int $ago) => tap($this->letter($deal, $text), function (Message $m) use ($deal, $ago) {
            $m->update(['date_at' => now()->subHours($ago)]);
            \App\Offers\Listeners\OnInsurerReply::queue($deal->fresh(), $m->fresh(['account', 'attachments']), loud: false);
        });
        $deal->forceFill(['created_at' => now()->subDay()])->save();
        $passport = $queue('Пришлите паспорт покупателя пожалуйста.', 5);
        $pickup = $queue('А это вывезли?', 3);
        $queue('Из залога вывели', 1);
        $this->sync();
        $task = Task::open()->staff()->where('offer_id', $deal->offer_id)->sole();
        $this->assertSame([Kind::LetterPickup, [$liza->id]], [$task->kind, $task->users->pluck('id')->all()], 'к сведению просьбу не прячет, вывоз — Лизе');
        $this->assertStringContainsString('и ещё: паспорт', $task->title);

        // Прочитали про вывоз — паспорт остаётся задачей.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reviews/done?read=1&message='.$pickup->id)->assertRedirect();
        $this->sync();
        $this->assertSame('deal:'.$deal->offer_id.':reply:passport', Task::open()->staff()->where('offer_id', $deal->offer_id)->sole()->key);

        // «Это про другое…» — задача уходит тому, чья тема.
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reviews/topic', ['message' => $passport->id, 'topic' => 'client'])->assertRedirect();
        $this->sync();
        $task = Task::open()->staff()->where('offer_id', $deal->offer_id)->sole();
        $this->assertSame(['deal:'.$deal->offer_id.':reply:client', [$liza->id]], [$task->key, $task->users->pluck('id')->all()]);
    }

    /** Письмо пришло, пока сделка была закрыта, — открыли снова, и оно в разборе (27.12.2026, Lixiang 7806/046/05065/26). */
    public function test_letter_during_closed_deal_is_reviewed_after_reopen(): void
    {
        $deal = $this->deal();
        $deal->forceFill(['closed_at' => now()->subDays(3)])->save();
        $this->letter($deal, 'Если клиент не заберет документы на ТС до 14 ч., ТС можно забрать только после праздников');
        $this->assertSame(0, ReplyReview::pending()->where('deal_id', $deal->id)->count());
        $deal->fresh()->activate();
        $this->assertSame(1, ReplyReview::pending()->where('deal_id', $deal->id)->count());
    }

    /** Слова поставщика: отказ — отказом, а не «Прочитать»; «принято» — не разбор (27.12.2026). */
    public function test_supplier_words(): void
    {
        $says = fn (string $text) => new Message(['direction' => 'in', 'from_email' => 'x@sovcomins.ru', 'text_body' => $text]);
        foreach (['Лот реализован.', 'Вынуждены отозвать предложение.'] as $text) {
            $this->assertTrue(\App\Offers\InsurerReplies::declines($says($text)), $text);
        }
        $this->assertFalse(\App\Offers\InsurerReplies::declines($says('ГОТС поступили на реализацию')));
        foreach (['Понял. Телефон передал.', 'Запросил.', 'Спасибо за ответ!'] as $text) {
            $this->assertTrue(\App\Offers\InsurerReplies::isThanks($says($text)), $text);
        }
        $this->assertFalse(\App\Offers\InsurerReplies::isThanks($says('Запросил. Когда заберёте?')));
    }

    private function loud(User $user): int
    {
        Counts::forget([$user->id]);

        return Counts::of($user->id)['all'];
    }

    private function todo(Deal $deal): ?array
    {
        return DealTabs::rows(collect([$deal->fresh()]))->first()['todo'];
    }

    private function sync(): void
    {
        Sync::$silent = true;
        TabIndex::rebuild();
        Sync::full(true);
    }

    private function window(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->get('http://crm.xcar.localhost/?view=staff&peek='.$this->offer->fresh()->number, ['Turbo-Frame' => 'detail']);
    }

    private function enter(string $name): void
    {
        app(EnterStage::class)($this->offer->fresh(), Stage::where('workflow_id', $this->offer->vendor->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail());
    }

    private function letter(Deal $deal, string $text): Message
    {
        $account = DB::table('mail_accounts')->where('slug', 'deal')->value('id') ?? DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => 'Убыток', 'offer_id' => $deal->offer_id, 'last_message_at' => now()]);

        return Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'expert@sovcomins.ru',
            'date_at' => now(), 'subject' => 'RE: Убыток', 'text_body' => $text]);
    }

    private function deal(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        Sync::$silent = true;
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        DB::table('task_owners')->update(['user_ids' => json_encode([$this->admin->id])]);
        $manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $this->offer = Offer::create(['vendor_id' => $vendor->id, 'supplier_vat' => 5, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $this->offer->forceFill(['state' => OfferState::Open])->save();
        $this->offer->car->update(['vin' => 'LZZ7CCWD8PC593777', 'year' => 2023, 'pts' => '164302109662152', 'color' => 'Белый']);
        $this->offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $this->enter('Приём подтверждений');
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($this->offer->fresh(), $manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Корабельников Роман', 'birth_at' => '1985-05-05', 'passport' => '11 11 111111', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2010-10-10', 'reg_address' => 'г. Москва']], $this->admin);
        $this->passportFor($deal->fresh()->contract->buyer);
        $owner = \App\Billing\Party::create(['kind' => 'company', 'name' => 'ПАО «Совкомбанк»', 'inn' => '4401116480']);
        DealContract::for($deal->fresh())->update(['seller_party_id' => $owner->id]);

        return $deal->fresh();
    }
}
