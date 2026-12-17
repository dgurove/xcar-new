<?php

namespace Tests\Feature;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Share\Caption;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * «Поделиться» покупателю менеджера — галкой (17.12.2026, владелец по Давиду Зайцева: «виден VIN и доступен шеринг, закупочные и
 * заявленные нигде, только продажные»). Ошибка здесь — закупочная или заявленная в тексте, который покупатель перешлёт дальше.
 */
class BuyerShareTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyer_shares_only_with_flag_and_only_sale_price(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        Storage::fake('public');
        Storage::fake('cache');
        $manager = User::create(['name' => 'Виталий Зайцев', 'phone' => '79000000001', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $buyer = User::create(['name' => 'Давид Б.', 'phone' => '79000000002', 'roles' => [Role::Buyer], 'approved_at' => now(), 'manager_id' => $manager->id,
            'buyer_sees' => 'all', 'buyer_access_at' => now()]);
        $offer = Offer::create(['vendor_id' => Vendor::create(['name' => 'Альфа тест'])->id, 'floor_price' => 900000, 'publish_price' => 950000,
            'asking_price' => 1200000, 'vin' => 'WDD1173431N669820', 'show_vin' => true]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->addMedia(UploadedFile::fake()->image('p.jpg', 200, 150))->toMediaCollection('photos');
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $offer = $offer->fresh();
        $this->assertTrue($offer->isVisibleTo($buyer));
        $site = fn (string $path = '') => 'http://xcar.localhost/offers/'.$offer->number.$path;
        $ids = $offer->visiblePhotos()->pluck('id')->all();

        $this->assertFalse($buyer->canShare());
        $this->actingAs($buyer)->post($site('/pdf'), ['photos' => $ids])->assertNotFound();

        $buyer->update(['buyer_share' => true]);
        $this->assertTrue($buyer->fresh()->canShare());
        $this->actingAs($buyer->fresh())->post($site('/pdf'), ['photos' => $ids])->assertOk();
        $fields = collect(Caption::fields($offer, $buyer->fresh()))->keyBy('key');
        $this->assertFalse($fields->has('publish_price'));
        $this->assertSame('1 200 000', str_replace("\u{00A0}", ' ', $fields['price']['value']));
        $this->assertSame('WDD11'.str_repeat('*', 12), $fields['vin']['value']);
        $text = json_encode(Caption::fields($offer, $buyer->fresh()), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('900', $text);
        $this->assertStringNotContainsString('950', $text);

        $buyer->update(['buyer_show_vin' => true]);
        $this->assertSame('WDD1173431N669820', collect(Caption::fields($offer, $buyer->fresh()))->keyBy('key')['vin']['value']);

        // «Выбранные» — VIN «всем» не хранится (галка там скрыта, но уходила формой); «Поделиться» — в любом режиме.
        $this->actingAs($manager)->put('http://xcar.localhost/buyers/'.$buyer->id.'/sees', ['buyer_sees' => 'picked', 'buyer_show_vin' => '1', 'buyer_share' => '1'])->assertRedirect();
        $this->assertFalse($buyer->fresh()->buyer_show_vin);
        $this->assertTrue($buyer->fresh()->buyer_share);
        $buyer->update(['buyer_sees' => 'all']);

        // Без доступа к предложениям — и без шеринга.
        $buyer->update(['buyer_access_at' => null]);
        $this->assertFalse($buyer->fresh()->canShare());
    }
}
