<?php

namespace Tests\Feature;

use App\Mail\Template;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\DealContract;
use App\Offers\DealScheme;
use App\Offers\Offer;
use App\Offers\OfferState;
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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * «Отправить реквизиты» в данных покупателя (30.11.2026, владелец по AC26K167284: «всегда иметь кнопку „Отправить реквизиты“ в CRM
 * в меню „Данные покупателя“») — письмо поставщику шаблоном шага реквизитов маршрута вендора.
 */
class RequisitesButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyer_data_sheet_offers_requisites_letter(): void
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Роман Мирошников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Альфа тест', 'deal_format' => 'supplier']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Alfa);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, 1050000), $admin, 30000, scheme: DealScheme::Insurer);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => '+7 900 555-44-33'], 'buyer' => ['kind' => 'person',
            'name' => 'Аракелян Валерий Иванович', 'birth_at' => '1999-09-07', 'passport' => '4519 391936', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2019-10-01', 'reg_address' => 'г. Москва']], $admin);

        $template = Template::where('name', 'Поставщику: реквизиты для счёта')->value('id');
        $offer = $offer->fresh();
        $url = '/work/mail/new?offer='.$offer->number.'&template='.$template;
        $this->assertSame($url, $deal->fresh()->requisitesLetterUrl());
        $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk()->assertSee('Проверить и отправить реквизиты');
        \App\Offers\Actions\CheckBuyer::mark($deal->fresh(), $admin);
        $html = $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->getContent();
        $this->assertStringContainsString('Отправить реквизиты поставщику', $html);
        $this->assertStringContainsString(e($deal->fresh()->requisitesLetterUrl()), $html);
    }
}
