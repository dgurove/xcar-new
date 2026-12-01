<?php

namespace Tests\Feature;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Аукцион — свойство сделки (01.12.2026, владелец по 770985/2026: «когда машина уходит на аукцион, это та же самая сделка, просто
 * менеджером выступает Совком»). Молча и дорого: без сделки не было ни данных покупателя, ни счёта, ни ДКП, ни расчёта с поставщиком.
 */
class AuctionDealTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_to_auction_opens_a_deal_that_waits_for_the_buyer(): void
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 217142, 'asking_price' => 320000])->fresh(), $admin, Track::Sale)->fresh();

        $this->actingAs($admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/auction', ['mode' => 'now'])
            ->assertSessionHasNoErrors()->assertSessionHas('toast', 'На аукционе: сделка, ждём данные покупателя');

        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->assertSame('auction', $deal->via);
        $this->assertNull($deal->buyer_id);
        $this->assertNull($deal->contract?->buyer_user_id);
        $this->assertSame(217142, $deal->amount);
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);
        $position = fn () => Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
        $this->assertSame('Запрос покупателя у поставщика', $position()->stage->name);

        // Во вкладке «На аукцион» и в «Сделках» — «Аукцион» вместо менеджера.
        $this->assertTrue(\App\Http\Admin\OfferController::scopeFor('auction', Offer::query(), true)->whereKey($offer->id)->exists());
        $this->assertSame('Аукцион', $deal->holderWord());

        // На странице — «Указать покупателя», без «Покупатель не найден».
        $this->actingAs($admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk()
            ->assertSee('Указать покупателя')->assertDontSee('Покупатель не найден');

        // Данные покупателя внесли в обычной шторке — шаг сам уходит на путь сделки.
        $this->actingAs($admin)->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/buyer-new', ['kind' => 'person'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/contract', ['buyer_id' => 'draft', 'buyer' => [
            'kind' => 'person', 'name' => 'Аллахяров Рустам Ильясович', 'birth_at' => '1997-01-01', 'passport' => '4519 391936',
            'passport_issued' => 'ГУ МВД', 'passport_issued_at' => '2017-01-01', 'passport_code' => '770-001', 'reg_address' => 'г. Нальчик, ул. Ленина, 1',
        ]])->assertSessionHasNoErrors();
        $this->assertSame('Аллахяров Рустам Ильясович', $deal->fresh()->contract->buyer->party->name);
        $this->assertSame('Забрать автомобиль', $position()->stage->name);
        $this->assertNotNull($deal->fresh()->buyer_party_id);
    }

    public function test_staff_phone_from_letter_is_not_an_owner_contact(): void
    {
        User::create(['name' => 'Екатерина', 'phone' => '79099119119', 'email' => 'kate@example.test', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $this->assertContains('79099119119', User::staffContacts()['phones']);
    }
}
