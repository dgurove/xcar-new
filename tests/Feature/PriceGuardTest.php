<?php

namespace Tests\Feature;

use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Точно?» перед ценой продажи под вопросом (02.11.2026, владелец: Lexus RX 2610142042 — закупочная 3 200 000, вписали
 * продажу 1 200 000, опубликовали, менеджеры подтвердили по ней). Ошибка молчалива и стоит денег: цену без согласия не
 * пишем, публикацию не пускаем, подтверждение ниже закупочной — «Вы уверены?», даже по цене продажи.
 */
class PriceGuardTest extends TestCase
{
    use RefreshDatabase;

    private const CRM = 'http://crm.xcar.localhost';

    private User $admin;

    private Offer $offer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000004', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест']);
        $this->offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 3200000])->fresh();
    }

    /** Ниже закупочной — никогда, и с согласием (20.12.2026, владелец: «железное правило»); по закупочной — «Точно?», как было. */
    public function test_price_below_floor_never_passes_by_floor_needs_consent(): void
    {
        $n = $this->offer->number;
        foreach ([[], ['price_ok' => '1']] as $ok) {
            $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/rate", ['asking_price' => '1 200 000'] + $ok)
                ->assertSessionHasErrors('asking_price')->assertSessionDoesntHaveErrors('price_check');
        }
        $this->assertNull($this->offer->fresh()->asking_price);

        $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/rate", ['asking_price' => '3 200 000'])->assertSessionHasErrors('price_check');
        $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/rate", ['asking_price' => '3 200 000', 'price_ok' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(3200000, $this->offer->fresh()->asking_price);
    }

    public function test_thin_and_typo_need_consent_normal_does_not(): void
    {
        $n = $this->offer->number;
        foreach (['3 240 000', '7 000 000'] as $price) {
            $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/rate", ['asking_price' => $price])
                ->assertSessionHasErrors('price_check');
        }
        $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/rate", ['asking_price' => '3 600 000'])->assertSessionHasNoErrors();
        $this->assertSame(3600000, $this->offer->fresh()->asking_price);
    }

    public function test_check_endpoint_tells_before_submit(): void
    {
        $n = $this->offer->number;
        $this->actingAs($this->admin)->postJson(self::CRM.'/offers/price-check', ['offer' => $n, 'asking_price' => '1 200 000'])
            ->assertOk()->assertJsonPath('warnings.0.title', 'Цена продажи ниже закупочной')->assertJsonPath('warnings.0.block', true);
        $this->actingAs($this->admin)->postJson(self::CRM.'/offers/price-check', ['offer' => $n, 'asking_price' => '3 600 000'])
            ->assertOk()->assertJsonCount(0, 'warnings');
    }

    public function test_publishing_below_floor_is_refused_even_with_consent(): void
    {
        $this->offer->forceFill(['asking_price' => 1200000])->save();
        $n = $this->offer->number;
        $this->actingAs($this->admin)->postJson(self::CRM.'/offers/price-check', ['offers' => [$n]])->assertJsonCount(1, 'warnings')->assertJsonPath('warnings.0.block', true);
        foreach ([[], ['price_ok' => '1']] as $ok) {
            $this->actingAs($this->admin)->post(self::CRM.'/offers/schedule', ['offers' => [$n], 'when' => 'now'] + $ok)
                ->assertSessionHasErrors('state')->assertSessionDoesntHaveErrors('price_check');
            $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/state", ['state' => 'open'] + $ok)->assertSessionHasErrors('state');
        }
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);
    }

    public function test_bid_below_floor_asks_even_at_asking_price(): void
    {
        $this->offer->forceFill(['asking_price' => 1200000])->save();
        $offer = $this->offer->fresh();
        $this->assertSame('low', $offer->bidZone(1200000));
        $this->assertSame('low', $offer->bidZone(3210000));
        $this->assertSame([], $offer->bidDiscounts());

        $offer->forceFill(['asking_price' => 3800000])->save();
        $this->assertSame('ok', $offer->fresh()->bidZone(3800000));
    }

    /** «Уценка» (28.12.2026, Андрей; `Offers\Markdown`): снизили — вопрос, ответ решает; без ответа ставится, подъём и уход из продажи снимают. */
    public function test_markdown_follows_answer_price_and_state(): void
    {
        $n = $this->offer->number;
        $this->offer->forceFill(['state' => OfferState::Open, 'asking_price' => 4000000, 'bids_close_at' => now()->addDays(3), 'published_at' => now()])->save();
        $ask = fn (array $d, ?User $by = null) => $this->actingAs($by ?? $this->admin)->postJson(self::CRM.'/offers/price-check', ['offer' => $n] + $d)->assertOk()->json('markdown');
        $edit = fn (array $d) => $this->actingAs($this->admin)->put(self::CRM."/offers/{$n}", $d + ['_fields' => array_keys(array_diff_key($d, ['markdown' => 1, 'price_ok' => 1]))])->assertSessionHasNoErrors();
        $marked = fn () => $this->offer->fresh()->marked_down_at !== null;

        $this->assertNull($ask(['asking_price' => '4 100 000']));
        $this->assertNull($ask(['asking_price' => '4 000 000']));
        $this->assertSame('Цена продажи 4 000 000 → 3 900 000 ₽', str_replace("\u{a0}", ' ', $ask(['asking_price' => '3 900 000'])));
        $edit(['asking_price' => '3 900 000', 'markdown' => '0']);
        $this->assertSame([3900000, false], [$this->offer->fresh()->asking_price, $marked()]);
        $edit(['asking_price' => '3 800 000', 'markdown' => '1']);
        $this->assertTrue($marked());
        $this->assertStringContainsString('метка «Уценка»', $this->offer->events()->latest('id')->first()->text());
        $edit(['asking_price' => '3 900 000']);
        $this->assertFalse($marked());

        // Стёрли и вписали ниже — снижение от последней цены; спросить некого (система) — метка встаёт сама.
        $update = app(\App\Offers\Actions\UpdateOffer::class);
        $update($this->offer->fresh(), ['asking_price' => null], null);
        $this->assertNotNull($ask(['asking_price' => '3 850 000']));
        $update($this->offer->fresh(), ['asking_price' => 3850000], null);
        $this->assertTrue($marked());
        $update($this->offer->fresh(), ['floor_price' => 3100000], null);
        $this->assertTrue($marked());

        // «⋯»: снять, поставить обратно; ушла в сделку — метки нет.
        $this->actingAs($this->admin)->delete(self::CRM."/offers/{$n}/markdown")->assertRedirect();
        $this->assertFalse($marked());
        $this->assertTrue(\App\Offers\Markdown::allows($this->offer->fresh()));
        $this->actingAs($this->admin)->post(self::CRM."/offers/{$n}/markdown")->assertRedirect();
        $this->assertTrue($marked());
        $this->offer->fresh()->forceFill(['state' => OfferState::Sold])->save();
        $this->assertFalse($marked());
    }

    /** На сайте метку и вкладку видит менеджер, покупатель — нет. */
    public function test_markdown_is_shown_to_managers_only(): void
    {
        $this->offer->forceFill(['state' => OfferState::Open, 'asking_price' => 4000000, 'bids_close_at' => now()->addDays(3), 'published_at' => now()->subDays(3), 'marked_down_at' => now()])->save();
        $manager = User::create(['name' => 'Рома', 'phone' => '79000000005', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $buyer = User::create(['name' => 'Покупатель', 'phone' => '79000000006', 'roles' => [Role::Buyer], 'manager_id' => $manager->id, 'approved_at' => now(), 'buyer_access_at' => now()]);
        $this->actingAs($manager)->get('/offers')->assertOk()->assertSee('view=markdown', false)->assertSee('card-tone--markdown', false);
        $this->actingAs($manager)->get('/offers?view=markdown')->assertOk()->assertSee('data-offer-number="'.$this->offer->number.'"', false);
        $this->actingAs($buyer)->get('/offers?view=markdown')->assertOk()->assertDontSee('Уценка')->assertDontSee('card-tone--markdown', false);
    }
}
