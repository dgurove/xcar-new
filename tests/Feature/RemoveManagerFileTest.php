<?php

namespace Tests\Feature;

use App\Notifications\YourTurnNotice;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\AnswerRequirement;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\RemoveManagerFile;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * «Убрать» своего файла менеджером (04.12.2026, `RemoveManagerFile`): шаг прошёл этим документом, сделку дальше не вели — файл уходит,
 * шаг снова ждёт документ, «Ваш ход» самому себе не приходит; чужой менеджер — 404; повели дальше — нельзя.
 */
class RemoveManagerFileTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_removes_own_file_and_step_returns(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000051', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000052', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $other = User::create(['name' => 'Иван Петров', 'phone' => '79000000053', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование убрать']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00999/26', 'floor_price' => 900000, 'asking_price' => 1100000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1150000), $admin, scheme: DealScheme::Insurer);
        $deal = $offer->fresh()->deal;
        $deal->forceFill(['signing_settlement_id' => \App\Cars\Settlement::create(['name' => 'Белгород', 'type' => 'г', 'region_code' => '31', 'rank' => 1])->id])->save();
        $stage = Stage::where('workflow_id', $workflow)->where('name', 'Оплата счёта')->firstOrFail();
        app(EnterStage::class)($offer->fresh(), $stage);
        $req = Requirement::where('deal_id', $deal->id)->where('stage_id', $stage->id)->whereNull('done_at')->firstOrFail();
        $file = $req->addMediaFromString('%PDF wrong')->usingFileName('Документ об оплате.pdf')->withCustomProperties(['sha' => 'r1'])->toMediaCollection('files');
        app(AnswerRequirement::class)($req->fresh(), $deal->fresh()->proofMove($stage), $manager);
        $this->assertNotNull($req->fresh()->done_at);
        $this->assertNotSame($stage->id, $offer->fresh()->position(Track::Sale)->stage_id);
        Notification::fake();

        $this->actingAs($other)->delete('http://xcar.localhost/deals/'.$deal->id.'/files/'.$file->id)->assertNotFound();
        $this->actingAs($manager)->delete('http://xcar.localhost/deals/'.$deal->id.'/files/'.$file->id)->assertRedirect();

        $this->assertNull(Media::find($file->id));
        $this->assertSame($stage->id, $offer->fresh()->position(Track::Sale)->stage_id);
        $this->assertTrue(Requirement::where('deal_id', $deal->id)->where('stage_id', $stage->id)->whereNull('done_at')->exists());
        Notification::assertNotSentTo($manager, YourTurnNotice::class);

        // Приложил снова, а сделку повели дальше — убрать уже нельзя.
        $again = Requirement::where('deal_id', $deal->id)->where('stage_id', $stage->id)->whereNull('done_at')->firstOrFail();
        $proof = $again->addMediaFromString('%PDF right')->usingFileName('Документ об оплате 2.pdf')->withCustomProperties(['sha' => 'r2'])->toMediaCollection('files');
        app(AnswerRequirement::class)($again->fresh(), $deal->fresh()->proofMove($stage), $manager);
        $position = $offer->fresh()->position(Track::Sale);
        $further = $position->stage->exits()->with('to')->get()->pluck('to')->filter()->first(fn (Stage $s) => $s->id !== $stage->id);
        $this->travel(2)->minutes();
        app(EnterStage::class)($offer->fresh(), $further, $admin);
        $this->assertSame(RemoveManagerFile::LATE, RemoveManagerFile::refusal($deal->fresh(), $proof));
        try {
            app(RemoveManagerFile::class)($deal->fresh(), $proof, $manager);
            $this->fail('Убрал после того, как сделку повели дальше');
        } catch (ValidationException) {
        }
        $this->assertNotNull(Media::find($proof->id));
    }
}
