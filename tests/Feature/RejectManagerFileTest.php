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
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Preset;
use App\Workflow\Requirement;
use App\Workflow\Stage;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * «Не тот файл…» (01.12.2026, `RejectManagerFile`): файл менеджера к просьбе шага удаляется, шаг тот же, менеджеру в чат причина и
 * снова просьба; подписанный договор — удаляется с отметкой «подписан».
 */
class RejectManagerFileTest extends TestCase
{
    use RefreshDatabase;

    public function test_wrong_file_is_removed_and_asked_again(): void
    {
        Notification::fake();
        Queue::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000041', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000042', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'АльфаСтрахование файл']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => '5491/046/00888/26', 'floor_price' => 900000, 'asking_price' => 1100000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $workflow = $vendor->fresh()->workflow(Track::Sale)->id;
        app(EnterStage::class)($offer, Stage::where('workflow_id', $workflow)->where('name', 'Приём подтверждений')->firstOrFail());
        app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1150000), $admin, scheme: DealScheme::Insurer);
        $deal = $offer->fresh()->deal;
        $stage = Stage::where('workflow_id', $workflow)->where('name', 'Оплата счёта')->firstOrFail();
        app(EnterStage::class)($offer->fresh(), $stage);
        $req = Requirement::where('deal_id', $deal->id)->where('stage_id', $stage->id)->whereNull('done_at')->firstOrFail();
        $file = $req->addMediaFromString('cat photo')->usingFileName('IMG_2034.jpg')->withCustomProperties(['sha' => 'x1'])->toMediaCollection('files');
        Notification::fake();

        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/files/'.$file->id.'/reject', ['reason' => 'Это фото машины, а не платёжка'])->assertRedirect();

        $this->assertNull(Media::find($file->id));
        $this->assertNull($req->fresh()->done_at);
        $this->assertSame($stage->id, $offer->fresh()->position(Track::Sale)->stage_id);
        $this->assertTrue(DB::table('chat_messages')->where('text', 'like', '%Это фото машины, а не платёжка%')->exists());
        Notification::assertSentTo($manager, YourTurnNotice::class);

        // Подписанный договор, приложенный к сделке: удаляется вместе с отметкой «подписан».
        $signed = $deal->addMediaFromString('%PDF dkp')->usingFileName('dkp.pdf')->withCustomProperties(['sha' => 'x2'])->toMediaCollection('signed_contract');
        $deal->forceFill(['contract_signed_at' => now(), 'contract_signed_by' => $manager->id])->save();
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/files/'.$signed->id.'/reject', ['reason' => 'Не подписан'])->assertRedirect();
        $this->assertNull(Media::find($signed->id));
        $this->assertNull($deal->fresh()->contract_signed_at);
    }
}
