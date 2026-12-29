<?php

namespace Tests\Feature;

use App\Cars\Brand;
use App\Http\Admin\OfferController;
use App\Offers\Actions\AskEstimates;
use App\Offers\Actions\ChangeOfferState;
use App\Offers\Actions\GiveEstimate;
use App\Offers\Actions\PlaceBid;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\CrmArea;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Галка модератора «Цена продажи, публикация и «Отдать»» (29.12.2026, владелец: Алине и Лизе; подтверждения принимает «только Андрей»):
 * `User::canSell`, `Offers\Selling`. Без неё всё как было.
 */
class ModeratorSaleTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    private User $admin;

    private User $seller;

    private User $plain;

    private User $manager;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        Storage::fake('private');
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $user = fn (string $name, int $n, Role $role, array $access = []) => tap(User::create(['name' => $name, 'phone' => '7900000000'.$n, 'roles' => [$role], 'approved_at' => now()]),
            fn (User $u) => $u->forceFill(['access' => $access])->save())->fresh();
        $this->admin = $user('Андрей Кузнецов', 1, Role::Admin);
        $this->seller = $user('Алина Ходасевич', 2, Role::Moderator, [CrmArea::Sale->value]);
        $this->plain = $user('Мария Иванова', 3, Role::Moderator, [CrmArea::Mail->value]);
        $this->manager = $user('Иван Орлов', 4, Role::Manager);
        // Завёл админ: без галки такого черновика модератор не видит.
        $this->offer = Offer::create(['vendor_id' => Vendor::create(['name' => 'Поставщик тест'])->id, 
            'brand_id' => Brand::firstOrCreate(['name' => 'Hyundai'], ['slug' => 'hyundai'])->id, 'floor_price' => 800000, 'garage_allowed' => true])->fresh();
        $this->offer->forceFill(['moderator_id' => $this->admin->id])->save();
        $this->offer->addMedia(UploadedFile::fake()->image('a.jpg', 800, 600))->toMediaCollection('photos');
    }

    private function url(string $tail = ''): string
    {
        return self::CRM.'/offers/'.$this->offer->fresh()->number.$tail;
    }

    /** Как окно: только тронутые поля (`_fields`). */
    private function save(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->put($this->url(), $data + ['_fields' => array_values(array_diff(array_keys($data), ['price_ok']))]);
    }

    private function publish(): Offer
    {
        $this->offer->forceFill(['asking_price' => 1000000])->save();

        return $this->offer = app(ChangeOfferState::class)($this->offer->fresh(), OfferState::Open, $this->admin)->fresh();
    }

    public function test_seller_prices_publishes_extends_and_withdraws(): void
    {
        $this->actingAs($this->seller);
        $this->get($this->url())->assertOk()->assertSee('Цена продажи');
        $this->get(self::CRM.'/offers?preset=unpriced')->assertOk()->assertSee('Hyundai');

        // Ниже закупочной цена не встаёт и ей, обычная встаёт.
        $this->save(['asking_price' => '700 000', 'price_ok' => '1'])->assertSessionHasErrors('asking_price');
        $this->save(['floor_price' => '800 000', 'asking_price' => '1 000 000'])->assertSessionHasNoErrors();
        $this->assertSame(1000000, (int) $this->offer->fresh()->asking_price);

        // Слот, из слота, сейчас. «Срочно» решает админ.
        $this->post($this->url('/state'), ['state' => 'open', 'when' => 'nearest'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->offer->fresh()->slot_at);
        $this->get($this->url())->assertOk()->assertSee('Убрать из слота');
        $this->post($this->url('/unschedule'))->assertRedirect();
        $this->assertNull($this->offer->fresh()->slot_at);
        $this->post($this->url('/state'), ['state' => 'open', 'when' => 'urgent'])->assertForbidden();
        $this->post($this->url('/state'), ['state' => 'open', 'when' => 'now'])->assertSessionHasNoErrors();
        $this->assertSame(OfferState::Open, $this->offer->fresh()->state);

        $until = $this->offer->fresh()->bids_close_at;
        $this->post($this->url('/extend'), ['minutes' => 60])->assertSessionHasNoErrors();
        $this->assertTrue($this->offer->fresh()->bids_close_at->gt($until));
        $this->get($this->url())->assertOk()->assertSee('Приём до');

        // Цена и показ у выставленной.
        $this->save(['asking_price' => '1 100 000', '_show' => '1', 'recommended' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([1100000, true], [(int) $this->offer->fresh()->asking_price, (bool) $this->offer->fresh()->recommended]);

        $this->post($this->url('/state'), ['state' => 'archived'])->assertForbidden();
        $this->post($this->url('/state'), ['state' => 'draft'])->assertSessionHasNoErrors();
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);
    }

    public function test_seller_takes_estimate_but_does_not_ask(): void
    {
        $estimate = app(AskEstimates::class)($this->offer, [$this->manager], $this->admin, [$this->manager->id => true])->first();
        app(GiveEstimate::class)($estimate, 950000, $this->manager);
        $this->actingAs($this->seller);
        $this->get($this->url())->assertOk()->assertSee('/estimates/'.$estimate->id.'/take', false)->assertDontSee('/estimates/'.$estimate->id.'/reject', false);
        $this->post($this->url('/estimates/'.$estimate->id.'/reject'))->assertNotFound();
        $this->post($this->url('/estimates'), ['managers' => [$this->manager->id]])->assertNotFound();
        $this->post($this->url('/estimates/'.$estimate->id.'/take'))->assertSessionHasNoErrors();
        $this->assertSame(950000, (int) $this->offer->fresh()->asking_price);
    }

    public function test_seller_gives_to_garage_and_to_deal(): void
    {
        $this->actingAs($this->seller)->get($this->url())->assertOk();
        $this->post($this->url('/give'), ['to' => 'garage', 'whom' => 'manager', 'manager_id' => $this->manager->id, 'where' => 'arrived', 'arrived_at' => now()->subDay()->format('Y-m-d')])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->manager->id, $this->offer->fresh()->garageCar?->manager_id);

        $second = $this->offer = Offer::create(['vendor_id' => $this->offer->vendor_id, 'floor_price' => 500000])->fresh();
        $this->post($this->url('/give'), ['to' => 'deal', 'manager_id' => $this->manager->id, 'amount' => '600 000', 'supplier_vat' => 'unknown', 'scheme_ok' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(OfferState::Sold, $second->fresh()->state);
    }

    /** Подтверждение менеджера есть: выбирает админ, «Отдать» и «Снять с продажи» не обходят его, а суммы и имени не видно. */
    public function test_confirmed_offer_waits_for_admin(): void
    {
        $offer = $this->publish();
        $offer->viewers()->updateOrCreate(['user_id' => $this->manager->id], ['opens_at' => now()]);
        $bid = app(PlaceBid::class)($offer->fresh(), $this->manager, 987654);
        $this->actingAs($this->seller);
        $this->get($this->url())->assertOk()->assertSee('Есть подтверждения, решает')->assertDontSee('987')->assertDontSee('Снять с продажи');
        $this->post($this->url('/give'), ['to' => 'garage', 'whom' => 'manager', 'manager_id' => $this->manager->id])->assertSessionHasErrors('state');
        $this->post($this->url('/state'), ['state' => 'draft'])->assertForbidden();
        $this->post(self::CRM.'/confirmations/'.$bid->id.'/accept', ['scheme_ok' => '1', 'supplier_vat' => 'unknown'])->assertNotFound();
        $this->assertSame(OfferState::Open, $this->offer->fresh()->state);
        $this->assertNull($this->offer->fresh()->deal);
        // Цена по-прежнему в её руках.
        $this->save(['asking_price' => '1 050 000'])->assertSessionHasNoErrors();
        $this->assertSame(1050000, (int) $this->offer->fresh()->asking_price);
    }

    public function test_admin_only_things_stay_closed(): void
    {
        $this->publish();
        $this->actingAs($this->seller);
        foreach (['/auction', '/markdown', '/urgent', '/no-bids', '/purge'] as $tail) {
            $this->post($this->url($tail))->assertNotFound();
        }
        $this->post(self::CRM.'/offers/schedule', ['offers' => [$this->offer->number], 'when' => 'now'])->assertNotFound();
        $this->assertSame([], array_intersect(['bids', 'done', 'refused', 'estimating'], array_keys(OfferController::presets($this->seller))));
        $this->assertSame([], array_diff(['unpriced', 'priced', 'slots', 'published'], OfferController::tabMine($this->seller)['keys']));
        $this->assertSame([], array_intersect(['unpriced', 'priced', 'slots', 'published'], OfferController::tabMine($this->plain)['keys']));
        $this->get(self::CRM.'/settings/users')->assertNotFound();
    }

    public function test_without_the_right_nothing_changes(): void
    {
        $mine = $this->offer = Offer::create(['vendor_id' => $this->offer->vendor_id, 'floor_price' => 800000])->fresh();
        $this->actingAs($this->plain)->get($this->url())->assertNotFound();
        $mine->forceFill(['moderator_id' => $this->plain->id])->save();
        $this->actingAs($this->plain);
        $this->get($this->url())->assertOk()->assertDontSee('Цена продажи, ₽');
        $this->save(['floor_price' => '810 000', 'asking_price' => '1 000 000'])->assertSessionHasNoErrors();
        $this->assertSame([810000, null], [(int) $mine->fresh()->floor_price, $mine->fresh()->asking_price]);
        $this->post($this->url('/state'), ['state' => 'open', 'when' => 'now'])->assertForbidden();
        $this->post($this->url('/give'), ['to' => 'garage', 'whom' => 'manager', 'manager_id' => $this->manager->id])->assertNotFound();
        $this->post($this->url('/extend'), ['minutes' => 60])->assertNotFound();
        $this->assertSame(OfferState::Draft, $mine->fresh()->state);
    }
}
