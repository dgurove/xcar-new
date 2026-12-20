<?php

namespace Tests\Feature;

use App\Notifications\OfferPublishedNotice;
use App\Notifications\TaskNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\AnswerReprice;
use App\Offers\Actions\ApplyReprice;
use App\Offers\Actions\ChangeOfferState;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SetNewPrice;
use App\Offers\Actions\UpdateOffer;
use App\Offers\DealScheme;
use App\Offers\DealState;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\PriceGuard;
use App\Offers\RepriceAsk;
use App\Tasks\Kind;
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
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 20.12.2026, VW Tayron 0760/046/16831/26: закупочную подняли переоценкой выше цены продажи, менеджер ответил «Не беру по новой цене», и
 * машина ушла всем по прежней цене, в минус 176 402. Теперь — шаг «Новая цена продажи» (`AskNewPrice`): с витрины снята, срочная задача,
 * дальше новая цена не ниже закупочной (`SetNewPrice`) или отказ. И цена продажи ниже закупочной — нигде и никогда.
 */
class RepriceRefusalStepTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $roman;

    private User $denis;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000031', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->roman = User::create(['name' => 'Владислав', 'phone' => '79000000018', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->denis = User::create(['name' => 'Денис', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа шаг цены', 'deal_format' => 'supplier']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 1784000, 'asking_price' => 1990000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open, 'published_at' => now()])->save();
        foreach ([$this->roman, $this->denis] as $m) {
            $offer->viewers()->create(['user_id' => $m->id, 'opens_at' => now(), 'notified_at' => now()]);
        }
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $this->offer = $offer->fresh();
    }

    /** Сделка Владислава, закупочная поднята выше цены продажи, вопрос ему «Спросить». */
    private function askedDeal(): \App\Offers\Deal
    {
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($this->offer, $this->roman, 1990000), $this->admin, 20000, scheme: DealScheme::Insurer);
        app(UpdateOffer::class)($this->offer->fresh(), ['floor_price' => 2166402], $this->admin);
        app(ApplyReprice::class)($this->offer->fresh()->pendingReprice, $this->admin, 2166402, [], 'ask');

        return $deal;
    }

    public function test_decline_takes_car_off_sale_into_new_price_step_with_urgent_task(): void
    {
        $deal = $this->askedDeal();
        app(AnswerReprice::class)->decline(RepriceAsk::where('deal_id', $deal->id)->sole(), $this->roman);

        $offer = $this->offer->fresh();
        $this->assertSame(DealState::Cancelled, $deal->fresh()->state);
        $this->assertSame(OfferState::Open, $offer->state);
        $this->assertNotNull($offer->new_price_at);
        $this->assertTrue($offer->bids_close_at->lte(now()));
        $this->assertSame(Stage::NEW_PRICE, $offer->stage()?->name);
        // В «Ходе сделки» пройденный подпункт — словами отказа и кто, а не именем этапа (20.12.2026, владелец: «галлюцинации»).
        $entered = $offer->events()->where('type', 'stage_entered')->latest('id')->first();
        $this->assertSame(['Отказ по новой цене', ['Владислав'], $this->roman->id], [$entered->payload['label'] ?? null, $entered->payload['what'] ?? null, $entered->user_id]);
        $step = \App\Workflow\Path::for($offer, Track::Sale)->firstWhere('state', \App\Workflow\Path::CURRENT);
        $subs = \App\Workflow\Substeps::for($offer->position(Track::Sale), $step['stages'], $deal);
        $done = $subs->firstWhere('state', \App\Workflow\Substeps::DONE);
        $this->assertSame(['Отказ по новой цене', ['Владислав']], [$done['name'] ?? null, $done['what'] ?? null]);
        // «Дальше» нет: решает админ, а не «приём подтверждений у менеджера».
        $this->assertCount(0, $subs->where('state', \App\Workflow\Substeps::WAIT));
        // «Отменить «Отказ по новой цене»» нет: откат вернул бы выбор, а машина осталась бы скрытой (21.12.2026); сервер тоже не пускает.
        $this->assertNull(\App\Workflow\Actions\StepBack::undoable($offer, Track::Sale));
        $this->actingAs($this->admin)->post('/offers/'.$offer->number.'/back', ['track' => 'sale']);
        $this->assertSame(Stage::NEW_PRICE, $offer->fresh()->stage()?->name);
        // Ни «Продлить» приёма, ни «Сделать срочным» у скрытой машины.
        $this->assertFalse(\App\Offers\Actions\MakeUrgent::allows($offer->forceFill(['bids_close_at' => now()->addDay()])));
        // Никому не видна: ни волн, ни показанным раньше, и «Нового предложения» по прежней цене нет.
        $this->assertSame(0, $offer->viewers()->count());
        $this->assertFalse($offer->isVisibleTo($this->denis));
        Notification::assertNotSentTo($this->denis, OfferPublishedNotice::class);

        \App\Tasks\Sync::full();
        $task = Task::open()->where('kind', Kind::NewPrice->value)->sole();
        $this->assertSame($offer->id, $task->offer_id);
        $this->assertTrue($task->users()->exists());
        Notification::assertSentTo($task->users()->first(), TaskNotice::class);
        // В пачке «Решить по отказам» её нет — своя задача.
        $this->assertSame(0, Task::open()->where('kind', Kind::BatchRefused->value)->count());
    }

    public function test_new_price_not_below_floor_then_on_sale_again(): void
    {
        $deal = $this->askedDeal();
        app(AnswerReprice::class)->decline(RepriceAsk::where('deal_id', $deal->id)->sole(), $this->roman);

        try {
            app(SetNewPrice::class)($this->offer->fresh(), $this->admin, 2100000);
            $this->fail('ниже закупочной выставилось');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asking_price', $e->errors());
        }
        $this->assertNotNull($this->offer->fresh()->new_price_at);

        app(SetNewPrice::class)($this->offer->fresh(), $this->admin, 2170000);
        $offer = $this->offer->fresh();
        $this->assertSame(2170000, (int) $offer->asking_price);
        $this->assertNull($offer->new_price_at);
        $this->assertNull($offer->refused_at);
        $this->assertTrue($offer->bids_close_at->isFuture());
        $this->assertSame('Приём подтверждений', $offer->stage()?->name);
        // Назад на «Новую цену продажи» не откатить: там обе кнопки уже отвечали бы «нельзя».
        $this->assertNull(\App\Workflow\Actions\StepBack::undoable($offer, Track::Sale));
        $this->assertFalse(\App\Workflow\Actions\ExtendDeadline::allows($offer->position(Track::Sale)));
        $this->assertTrue($offer->isVisibleTo($this->denis));
        // «Новое предложение» — как у любой публикации: отметка волны, пачкой после тишины (`NotifyViewers`, `NotifyNewOffers`).
        $this->assertNotNull($offer->viewers()->where('user_id', $this->denis->id)->value('notified_at'));
        \App\Tasks\Sync::full();
        $this->assertSame(0, Task::open()->where('kind', Kind::NewPrice->value)->count());
    }

    public function test_drop_from_the_step_archives_by_route(): void
    {
        $deal = $this->askedDeal();
        app(AnswerReprice::class)->decline(RepriceAsk::where('deal_id', $deal->id)->sole(), $this->roman);

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$this->offer->number.'/refuse', ['next' => 'drop'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $offer = $this->offer->fresh();
        $this->assertSame(OfferState::Archived, $offer->state);
        $this->assertNull($offer->new_price_at);
        $this->assertSame('Подтверждений не поступило', $offer->stage()?->name);
    }

    public function test_step_exits_are_not_buttons(): void
    {
        $deal = $this->askedDeal();
        app(AnswerReprice::class)->decline(RepriceAsk::where('deal_id', $deal->id)->sole(), $this->roman);
        $exit = $this->offer->fresh()->stage()->exits()->where('label', 'Новая цена назначена')->sole();

        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$this->offer->number.'/exit/'.$exit->id)->assertSessionHasErrors('route');
        $this->assertNotNull($this->offer->fresh()->new_price_at);
    }

    public function test_any_refusal_below_floor_goes_to_the_step(): void
    {
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($this->offer, $this->roman, 1990000), $this->admin, 20000, scheme: DealScheme::Insurer);
        // Закупочная поднята «Обновить» без вопроса, а потом менеджер отказался от сделки.
        app(UpdateOffer::class)($this->offer->fresh(), ['floor_price' => 2166402], $this->admin);
        app(ApplyReprice::class)($this->offer->fresh()->pendingReprice, $this->admin, 2166402, [], 'update', dealAmount: 2200000);
        app(ChangeOfferState::class)($this->offer->fresh(), OfferState::Open, $this->roman, refused: true);

        $offer = $this->offer->fresh();
        $this->assertSame(DealState::Cancelled, $deal->fresh()->state);
        $this->assertNotNull($offer->new_price_at);
        $this->assertSame(0, $offer->viewers()->count());
        Notification::assertNotSentTo($this->denis, OfferPublishedNotice::class);
    }

    public function test_floor_rising_over_asking_on_sale_takes_it_off(): void
    {
        // Вход изнутри блока приёма, как у VW 2610162184 (приём → «Выбор подтверждения» → шаг): пройденным — одна строка входа.
        $choosing = Stage::where('workflow_id', $this->offer->stage()->workflow_id)->where('name', 'Выбор подтверждения')->firstOrFail();
        app(EnterStage::class)($this->offer->fresh(), $choosing);
        app(UpdateOffer::class)($this->offer->fresh(), ['floor_price' => 2166402], null, ['why' => 'Закупочная от оценочной']);

        $offer = $this->offer->fresh();
        $this->assertNotNull($offer->new_price_at);
        $this->assertSame(0, $offer->viewers()->count());
        $this->assertSame(Stage::NEW_PRICE, $offer->stage()?->name);
        $step = \App\Workflow\Path::for($offer, Track::Sale)->firstWhere('state', \App\Workflow\Path::CURRENT);
        $done = \App\Workflow\Substeps::for($offer->position(Track::Sale), $step['stages'])->where('state', \App\Workflow\Substeps::DONE);
        $this->assertSame(['Закупочная выше цены продажи'], $done->pluck('name')->values()->all());
    }

    public function test_price_below_floor_never_passes_even_with_consent(): void
    {
        foreach ([fn () => PriceGuard::assertPrices(1990000, 2166402, true), fn () => PriceGuard::assert($this->offer, ['asking_price' => 1500000], true),
            fn () => ChangeOfferState::assertReady($this->offer->forceFill(['floor_price' => 2166402]))] as $i => $try) {
            try {
                $try();
                $this->fail('прошло ниже закупочной: '.$i);
            } catch (ValidationException $e) {
                $this->assertStringContainsString('ниже закупочной', implode(' ', \Illuminate\Support\Arr::flatten($e->errors())));
            }
        }
        // По закупочной и тонкая наценка — по-прежнему «Точно?» с согласием.
        PriceGuard::assertPrices(1784000, 1784000, true);
        $this->assertTrue(true);
    }
}
