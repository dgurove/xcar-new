<?php

namespace Tests\Feature;

use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\CancelDeal;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\TabIndex;
use App\Tasks\Actions\PassTask;
use App\Tasks\Draft;
use App\Tasks\Kind;
use App\Tasks\Owners;
use App\Tasks\Sync;
use App\Tasks\Task;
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
use Tests\TestCase;

/**
 * Задачи — вывод из состояния (13.12.2026, `App\Tasks\Sync`). Ошибки молчаливые: задача не открылась (дело никто не видит), не
 * закрылась (мусор копится), вернулась по раскладке после «Передать…», две задачи по одной машине у человека.
 */
class TasksSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $moderator;

    private function deal(): Offer
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        Sync::$silent = true;
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->moderator = User::create(['name' => 'Лиза', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Макаров Дмитрий', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        // Письма поставщику — модератору (как Лиза и Алина), всё нераспределённое — админу.
        DB::table('task_owners')->where('kind', 'letter')->whereNull('vendor_id')->update(['user_ids' => json_encode([$this->moderator->id])]);
        DB::table('task_owners')->where('kind', Kind::FALLBACK)->update(['user_ids' => json_encode([$this->admin->id])]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '7805/046/01591/26', 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1000000), $this->admin, 30000, scheme: DealScheme::forOffer($offer->fresh()), ownerPrice: 900000);
        TabIndex::rebuild();

        return $offer->fresh();
    }

    public function test_deal_todo_opens_one_task_and_closes_when_deal_goes(): void
    {
        $offer = $this->deal();
        $open = Task::open()->staff()->where('offer_id', $offer->id)->with('users')->get();
        $todo = DB::table('offer_tab_index')->where('kind', 'deal')->where('offer_id', $offer->id)->value('todo');
        $this->assertNotNull($todo, 'дело сделки лежит в раскладке');
        $this->assertCount(1, $open, 'одна задача по машине');
        $this->assertNotEmpty($open->first()->users, 'ничьих задач нет');
        $this->assertSame(['opened' => 0, 'closed' => 0, 'updated' => 0], Sync::full(true), 'повторная сверка ничего не меняет');

        // Передали админу — раскладка её больше не трогает.
        $task = $open->first();
        app(PassTask::class)($task, $this->moderator, [$this->admin->id]);
        Sync::full(true);
        $this->assertSame([$this->admin->id], $task->fresh()->users()->pluck('users.id')->all());

        // Сделку отменили — задача закрылась молча.
        app(CancelDeal::class)($offer->deal, $this->admin);
        TabIndex::rebuild();
        $this->assertSame(Task::MOOT, $task->fresh()->outcome);
        $this->assertSame(0, Task::open()->staff()->where('offer_id', $offer->id)->count());
    }

    /**
     * Сохранение не ждёт полного пересчёта вкладок (26.12.2026: замок держался около 7 с, и кнопки CRM и парковки стояли до 10 с), а
     * пересчёт не затирает машину, которую за это время пересчитал чей-то POST. Ошибка молчалива: строка просто встала бы не туда.
     */
    public function test_patch_does_not_wait_for_full_rebuild_and_survives_it(): void
    {
        $offer = $this->deal();
        $tab = fn () => DB::table('offer_tab_index')->where('kind', 'deal')->where('offer_id', $offer->id)->value('tab');
        $was = $tab();
        $task = Task::open()->staff()->where('offer_id', $offer->id)->firstOrFail();

        // Полный пересчёт идёт (его замок занят) — свой POST проходит, а не ждёт до срока.
        $build = \Illuminate\Support\Facades\Cache::lock('tab-index-build', 60);
        $this->assertTrue($build->get());
        $from = microtime(true);
        TabIndex::patch([$offer->id], microtime(true));
        $this->assertLessThan(5, microtime(true) - $from);
        $build->release();

        // POST пересчитал машину позже начала полного: её строку и задачу полный не трогает.
        DB::table('offer_tab_index')->where('kind', 'deal')->where('offer_id', $offer->id)->update(['tab' => 'fresh']);
        $task->forceFill(['title' => 'Свежая'])->saveQuietly();
        \Illuminate\Support\Facades\Cache::put('tab-index-patched', [$offer->id => microtime(true) + 60], 60);
        TabIndex::rebuild();
        $this->assertSame('fresh', $tab());
        $this->assertSame('Свежая', $task->fresh()->title);

        // Отметка старая — полный снова главный.
        \Illuminate\Support\Facades\Cache::forget('tab-index-patched');
        TabIndex::rebuild();
        $this->assertSame($was, $tab());
        $this->assertNotSame('Свежая', $task->fresh()->title);
    }

    /** Дела одной машины — по очереди (22.12.2026): письмо раньше шага, тихое громкого не держит, вывоз — своей дорожкой. */
    public function test_one_task_per_car_in_turn(): void
    {
        $liza = User::create(['name' => 'Лиза', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $alina = User::create(['name' => 'Алина', 'phone' => '79000000004', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $plan = Sync::plan([
            new Draft(key: 'contract', kind: Kind::Contract, title: 'Договор', offerId: 5, users: [$alina->id]),
            new Draft(key: 'reply', kind: Kind::Reply, title: 'Прочитать', offerId: 5, users: [$liza->id]),
            new Draft(key: 'mail', kind: Kind::PickupMail, title: 'Письмо про вывоз', offerId: 5, users: [$liza->id]),
            new Draft(key: 'cdek', kind: Kind::Cdek, title: 'СДЭК', offerId: 5, users: [$liza->id]),
            new Draft(key: 'assign', kind: Kind::PickupAssign, title: 'Исполнитель', offerId: 5, users: [$liza->id]),
            new Draft(key: 'payout', kind: Kind::Payout, title: 'Оплатить', offerId: 6, users: [$liza->id]),
            new Draft(key: 'check', kind: Kind::PayCheck, title: 'Проверить', offerId: 6, users: [$alina->id]),
        ], new Owners);
        $this->assertSame(['reply', 'assign', 'check'], array_values(array_intersect(['reply', 'mail', 'contract', 'assign', 'cdek', 'check', 'payout'], array_keys($plan))));
        $this->assertSame([$liza->id], $plan['reply'][1]);

        // Ответственный один (27.12.2026): назвали двоих — делает первый.
        $this->assertSame([$alina->id], (new Owners)->for(new Draft(key: 'x', kind: Kind::Contract, title: 'Договор', offerId: 7, users: [$alina->id, $liza->id])));
    }

    /** Несрочное — не задача (27.12.2026, `Kind::DROPPED`): дело остаётся в раскладке, задачи нет, прежняя закрыта «неактуально». */
    public function test_dropped_kinds_make_no_tasks(): void
    {
        $offer = $this->deal();
        $todo = fn (string $key, array $more = []) => \App\Tasks\Sources\Deals::draft($offer->id, $more + ['key' => $key, 'title' => 'Дело']);
        $this->assertNull($todo('stage:Оплата поставщику', ['quiet' => true]));
        $this->assertNull($todo('request:1'));
        $this->assertSame(Kind::Docs, $todo('letter:docs', ['title' => 'Отправить документы'])->kind);
        $this->assertSame([], array_values(array_filter(Sync::drafts(null), fn (Draft $d) => in_array($d->kind, Kind::DROPPED, true))));

        $old = Task::create(['key' => 'batch:batch_done', 'kind' => Kind::BatchDone, 'origin' => Task::SYSTEM, 'title' => 'Без подтверждений: 590', 'count' => 590]);
        Sync::full(true);
        $this->assertSame(Task::MOOT, $old->fresh()->outcome);
    }

    /**
     * «Ждём поставщика» (27.12.2026, владелец по Т-Страхованию): подтверждения есть, а письма поставщика ещё нет — не дело, своя группа
     * последней; письмо пришло — «Выбрать» и задача.
     */
    public function test_bids_wait_for_supplier_letter(): void
    {
        $this->deal();
        $vendor = Vendor::create(['name' => 'Т тест', 'waits_letter' => true]);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::TBank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'AUT-26-1013306', 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'published_at' => now()->subDays(5)])->save();
        $manager = User::where('phone', '79000000002')->firstOrFail();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(PlaceBid::class)($offer->fresh(), $manager, 1000000);
        $offer->forceFill(['bids_close_at' => now()->subDays(20)])->save();
        $group = fn () => Offer::whereKey($offer->id)->selectRaw('('.\App\Http\Admin\OfferController::PICK_GROUP.') as g')->value('g');
        $tasks = fn () => tap(null, fn () => TabIndex::rebuild()) ?? Task::open()->where('kind', Kind::BatchBids->value)->count();
        $this->assertSame([6, 0], [$group(), $tasks()]);
        // Поставщик, что писем не обещал (маршрут — копия того же), и отдавший машину сам через b2b — не ждут.
        $vendor->update(['waits_letter' => false]);
        $this->assertSame(0, $group());
        $vendor->update(['waits_letter' => true]);
        $offer->forceFill(['partner_claimed_at' => now()])->save();
        $this->assertSame(0, $group());
        $offer->forceFill(['partner_claimed_at' => null])->save();
        $page = $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers?preset=bids&vid=table')->assertOk();
        $page->assertSee('Ждём поставщика');

        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'offer', 'title' => 'offer', 'email' => 'offer@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = \App\Mail\Thread::create(['account_id' => $account, 'subject' => 'AUT-26-1013306', 'offer_id' => $offer->id, 'last_message_at' => now()]);
        \App\Mail\Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'm.kardysheva@tinsurance.ru',
            'subject' => 'AUT-26-1013306', 'date_at' => now(), 'text_body' => 'Предлагаем принять участие в оценке ТС']);
        $this->assertSame([0, 1], [$group(), $tasks()]);
        $task = Task::open()->where('kind', Kind::BatchBids->value)->first();
        $this->assertTrue($task->since->isToday(), 'срок — от письма, а не от конца приёма');
    }
}
