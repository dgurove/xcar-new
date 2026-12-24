<?php

namespace Tests\Feature;

use App\Notifications\TakeApprovalDecidedNotice;
use App\Notifications\TakeApprovalNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\TakeApproval;
use App\Offers\TakeApprovals;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Беру в работу» за менеджера от модератора — с согласованием админа (07.12.2026, `Offers\TakeApprovals`): просьба не двигает
 * сделку, согласовал админ — шаг прошёл за менеджера; не согласовал — стоит; менеджер ответил сам — просьба гаснет; молчат 15 минут
 * — снова, ночью нет. Менеджер с `staff_takes` (Сахиб) — модератор жмёт сразу.
 */
class TakeApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $moderator;

    private User $manager;

    private function deal(bool $staffTakes = false): array
    {
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей Админ', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->moderator = User::create(['name' => 'Алина Модератор', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Иван Менеджер', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now(), 'staff_takes' => $staffTakes]);
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1000000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer, $this->manager, 1000000), $this->admin, scheme: DealScheme::Prime);
        $this->supplierTold($offer);
        $position = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage.exits.to')->firstOrFail();

        return [$offer->fresh(), $deal, $position];
    }

    /** Сделка на «Согласии менеджера»: админ спросил менеджера. */
    private function asked(Offer $offer, \Closure $position): void
    {
        $agreed = $position()->stage->exits->firstWhere('label', 'Поставщик согласовал');
        $this->actingAs($this->admin)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$agreed->id}")->assertRedirect();
        $this->assertSame('Согласие менеджера', $position()->stage->name);
    }

    public function test_moderator_asks_and_admin_approves(): void
    {
        [$offer, $deal, $position] = $this->deal();
        $this->asked($offer, $position);
        Notification::fake();
        $take = $position()->stage->exits->firstWhere('label', 'Беру в работу');

        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager', 'approval_note' => 'по телефону в 14:20'])
            ->assertRedirect()->assertSessionHas('toast');
        $this->assertSame('Согласие менеджера', $position()->stage->name);
        $a = TakeApproval::firstOrFail();
        $this->assertSame(TakeApproval::EXIT, $a->kind);
        $this->assertSame('по телефону в 14:20', $a->note);
        Notification::assertSentTo($this->admin, TakeApprovalNotice::class);
        // Вторая просьба по той же сделке — ошибкой, а не второй записью.
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager'])->assertSessionHasErrors('take');
        // Согласовать может только админ.
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/take-approval/{$a->id}/approve")->assertStatus(403);

        $this->actingAs($this->admin)->post("http://crm.xcar.localhost/offers/{$offer->number}/take-approval/{$a->id}/approve")->assertRedirect();
        $this->assertSame('Подтверждение покупки', $position()->stage->name);
        $this->assertSame(TakeApproval::APPROVED, $a->fresh()->decision);
        $r = Requirement::where('deal_id', $deal->id)->latest('id')->first();
        $this->assertSame('staff', $r->answer['closed_by']);
        $this->assertSame($this->moderator->id, $r->answer['by']);
        Notification::assertSentTo($this->moderator, TakeApprovalDecidedNotice::class);
    }

    public function test_already_agreed_waits_for_approval(): void
    {
        [$offer, , $position] = $this->deal();
        $agreed = $position()->stage->exits->firstWhere('label', 'Поставщик согласовал');
        $before = $position()->stage->name;
        Notification::fake();
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$agreed->id}", ['then_take' => 1])->assertRedirect();
        $this->assertSame($before, $position()->stage->name);
        $a = TakeApproval::firstOrFail();
        $this->assertSame(TakeApproval::CONSENT, $a->kind);

        TakeApprovals::decide($a, true, $this->admin);
        $this->assertSame('Подтверждение покупки', $position()->stage->name);
    }

    public function test_declined_keeps_the_step(): void
    {
        [$offer, , $position] = $this->deal();
        $this->asked($offer, $position);
        Notification::fake();
        $take = $position()->stage->exits->firstWhere('label', 'Беру в работу');
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager']);
        $a = TakeApproval::firstOrFail();
        $this->actingAs($this->admin)->post("http://crm.xcar.localhost/offers/{$offer->number}/take-approval/{$a->id}/decline")->assertRedirect();
        $this->assertSame('Согласие менеджера', $position()->stage->name);
        $this->assertSame(TakeApproval::DECLINED, $a->fresh()->decision);
        // Решённую второй раз не решить.
        $this->assertNull(TakeApprovals::decide($a, true, $this->admin));
        $this->assertSame('Согласие менеджера', $position()->stage->name);
    }

    public function test_manager_answers_himself_and_request_goes_void(): void
    {
        [$offer, $deal, $position] = $this->deal();
        $this->asked($offer, $position);
        Notification::fake();
        $take = $position()->stage->exits->firstWhere('label', 'Беру в работу');
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager']);
        $a = TakeApproval::firstOrFail();

        app(AnswerRequirement::class)($deal->fresh()->openRequirement, $take, $this->manager);
        $this->assertSame('Подтверждение покупки', $position()->stage->name);
        $this->assertSame(TakeApproval::VOID, $a->fresh()->decision);
    }

    public function test_staff_takes_manager_skips_approval(): void
    {
        [$offer, , $position] = $this->deal(staffTakes: true);
        $this->asked($offer, $position);
        $take = $position()->stage->exits->firstWhere('label', 'Беру в работу');
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager'])->assertRedirect();
        $this->assertSame('Подтверждение покупки', $position()->stage->name);
        $this->assertSame(0, TakeApproval::count());
    }

    public function test_reminds_every_15_minutes_but_not_at_night(): void
    {
        [$offer, , $position] = $this->deal();
        $this->asked($offer, $position);
        Notification::fake();
        $take = $position()->stage->exits->firstWhere('label', 'Беру в работу');
        $this->actingAs($this->moderator)->post("http://crm.xcar.localhost/offers/{$offer->number}/exit/{$take->id}", ['for' => 'manager']);
        $a = TakeApproval::firstOrFail();

        $noon = Carbon::parse('2026-12-07 12:00', 'Europe/Moscow');
        $a->update(['pinged_at' => $noon->copy()->subMinutes(10)]);
        $this->assertSame(0, TakeApprovals::sweep($noon));
        $a->update(['pinged_at' => $noon->copy()->subMinutes(16)]);
        $this->assertSame(1, TakeApprovals::sweep($noon));
        $this->assertSame(2, $a->fresh()->pings);

        $night = Carbon::parse('2026-12-07 23:30', 'Europe/Moscow');
        $a->update(['pinged_at' => $night->copy()->subHour()]);
        $this->assertSame(0, TakeApprovals::sweep($night));
    }
}
