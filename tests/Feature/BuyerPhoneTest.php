<?php

namespace Tests\Feature;

use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\Actions\SaveDealContract;
use App\Offers\Deal;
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
 * Телефон покупателя (02.12.2026): вносит и видит только CRM (`billing_parties.phone`), менеджер на сайте его не видит и прислать
 * не может — правила кабинета без него. Утечка между ролями: молча и дорого.
 */
class BuyerPhoneTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'http://xcar.localhost';

    private User $admin;

    private User $manager;

    private function deal(): Deal
    {
        Storage::fake('private');
        Notification::fake();
        $this->app['db']->extend('pgsql_async', fn () => $this->app['db']->connection('pgsql'));
        $this->admin = User::create(['name' => 'Владелец', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->manager = User::create(['name' => 'Дмитрий Макаров', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 944000, 'asking_price' => 1050000, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $this->manager->id, 'opens_at' => now()]);
        app(EnterStage::class)($offer, Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', 'Приём подтверждений')->firstOrFail());
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $this->manager, 1050000), $this->admin, 30000, scheme: DealScheme::Prime);
        app(SaveDealContract::class)(DealContract::for($deal->fresh()), ['buyer_id' => 'new', 'new_buyer' => ['phone' => null], 'buyer' => ['kind' => 'person',
            'name' => 'Аракелян Валерий Иванович', 'birth_at' => '1999-09-07', 'passport' => '4519 391936', 'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2019-10-01', 'reg_address' => 'г. Москва']], $this->manager);

        return $deal->fresh();
    }

    private function person(): array
    {
        return ['kind' => 'person', 'name' => 'Аракелян Валерий Иванович', 'birth_at' => '07.09.1999', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '01.10.2019', 'reg_address' => 'г. Москва'];
    }

    public function test_crm_saves_buyer_phone_and_manager_cannot(): void
    {
        $deal = $this->deal();
        $crm = 'http://'.config('xcar.crm_host');

        // CRM: поле есть, телефон сохраняется приведённым и виден строкой в «Покупателе».
        $this->actingAs($this->admin)->get($crm.'/offers/'.$deal->offer->number)->assertOk();
        $this->actingAs($this->admin)->put($crm.'/work/deals/'.$deal->id.'/contract', ['buyer' => $this->person() + ['phone' => '8 (916) 123-45-67, +7 903 111-22-33']])
            ->assertSessionHasNoErrors();
        $party = DealContract::for($deal->fresh())->buyer->party->fresh();
        $this->assertSame('79161234567', $party->phone);
        $this->assertSame(['79161234567', '79031112233'], $party->phones);
        $this->actingAs($this->admin)->get($crm.'/offers/'.$deal->offer->number)->assertSee('+7 916 123-45-67')->assertSee('+7 903 111-22-33');

        // Сайт: поля нет, присланный руками телефон не пишется, номер менеджеру не виден.
        $page = $this->actingAs($this->manager)->get(self::SITE.'/deals/'.$deal->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('buyer[phone]', $page);
        $this->assertStringNotContainsString('916 123-45-67', $page);
        $this->actingAs($this->manager)->put(self::SITE.'/deals/'.$deal->id.'/contract', ['buyer' => $this->person() + ['phone' => '+7 999 000-00-00']]);
        $this->assertSame('79161234567', $party->fresh()->phone);
        $this->assertSame(['79161234567', '79031112233'], $party->fresh()->phones);
    }
}
