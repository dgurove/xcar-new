<?php

namespace Tests\Feature;

use App\Cars\Brand;
use App\Cars\CarModel;
use App\Offers\Offer;
use App\Offers\Pricing;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Условия B2B (01.12.2026, владелец: «условия выставляем МЫ для страховых, они, вводя оценку, выбирают»). Деньги и доступ:
 * закупочная — по ступеням выбранного условия и только показанного своему вендору; ступени по умолчанию у вендора — первого
 * условия; раздел «Настройки → B2B» — только админу; свой сотрудник страховой видит только свой вендор; старый хост — 301.
 */
class B2bTermsTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $alfa;

    private Vendor $t;

    private User $alfaMan;

    private User $admin;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alfa = Vendor::where('name', 'АльфаСтрахование')->firstOrFail();
        $this->t = Vendor::where('name', 'Т-Страхование')->firstOrFail();
        $this->brand = Brand::resolve('Kia');
        CarModel::resolve($this->brand, 'Rio');
        $this->alfaMan = User::create(['name' => 'Ирина Соколова', 'login' => 'alfa.partner', 'roles' => [Role::Supplier], 'vendor_id' => $this->alfa->id, 'approved_at' => now()]);
        $this->admin = User::create(['name' => 'Админ', 'phone' => '79990000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        // Условия, что завела миграция по данным вендоров, — свои у каждого теста.
        B2bTerm::query()->delete();
    }

    private function draft(string $ref): Offer
    {
        return Offer::create(['vendor_id' => $this->alfa->id, 'claim_ref' => $ref, 'brand_id' => $this->brand->id, 'model_id' => CarModel::where('brand_id', $this->brand->id)->value('id')]);
    }

    private function terms(): array
    {
        $std = B2bTerm::create(['vendor_id' => $this->alfa->id, 'name' => 'Стандарт', 'position' => 0, 'active' => true, 'floor_rules' => Pricing::RULES]);
        $now = B2bTerm::create(['vendor_id' => $this->alfa->id, 'name' => 'Buy now', 'position' => 1, 'active' => true, 'floor_rules' => [[null, 0, 15]], 'final_price' => true, 'pay_days' => 3]);
        $hidden = B2bTerm::create(['vendor_id' => $this->alfa->id, 'name' => 'Скрытое', 'position' => 2, 'active' => false, 'floor_rules' => [[null, 0, 50]]]);
        $foreign = B2bTerm::create(['vendor_id' => $this->t->id, 'name' => 'Чужое', 'position' => 0, 'active' => true, 'floor_rules' => [[null, 0, 40]]]);

        return [$std, $now, $hidden, $foreign];
    }

    public function test_price_follows_chosen_term_and_keeps_snapshot(): void
    {
        [, $now, $hidden, $foreign] = $this->terms();
        $offer = $this->draft('0001/046/10001/26');
        $put = fn (Offer $o, $term) => $this->actingAs($this->alfaMan)->putJson(Surface::Partner->url('/offers/'.$o->id), ['value' => '1 000 000', 'b2b_term_id' => $term, '_fields' => ['value', 'b2b_term_id']]);

        $put($offer, $now->id)->assertOk()->assertJson(['floor' => 1_150_000]);
        $offer->refresh();
        $this->assertSame($now->id, $offer->b2b_term_id);
        $this->assertSame('Buy now', $offer->b2b_term['name']);
        $this->assertTrue($offer->b2b_term['final_price']);
        $this->assertSame([[null, 0, 15]], Pricing::rulesFor($offer));
        $this->assertSame('Buy now', B2bTerm::finalName($offer));

        // Правка условия потом снимок не трогает.
        $now->update(['name' => 'Buy now 2', 'floor_rules' => [[null, 0, 20]]]);
        $this->assertSame('Buy now', $offer->refresh()->b2b_term['name']);

        // Скрытое и чужое условие — по умолчанию (первое показанное).
        foreach ([$hidden->id, $foreign->id, 999999] as $i => $id) {
            $o = $this->draft('0001/046/1001'.$i.'/26');
            $put($o, $id)->assertOk()->assertJson(['floor' => 1_100_000]);
            $this->assertSame('Стандарт', $o->refresh()->b2b_term['name']);
        }

        // «Отправить» пишет условие в «Историю».
        $this->actingAs($this->alfaMan)->post(Surface::Partner->url('/offers/'.$offer->id.'/send'))->assertRedirect();
        $this->assertTrue($offer->events()->where('payload->text', 'Поставщик отправил цену, условия «Buy now»')->exists());
    }

    public function test_vendor_default_rules_come_from_first_shown_term(): void
    {
        $this->assertSame(1_100_000, Pricing::fromAmount($this->alfa->id, 1_000_000)['floor_price']);
        B2bTerm::create(['vendor_id' => $this->alfa->id, 'name' => 'Скрытое', 'position' => 0, 'active' => false, 'floor_rules' => [[null, 0, 50]]]);
        B2bTerm::create(['vendor_id' => $this->alfa->id, 'name' => 'Стандарт', 'position' => 1, 'active' => true, 'floor_rules' => [[null, 0, 20]]]);
        $this->assertSame(1_200_000, Pricing::fromAmount($this->alfa->id, 1_000_000)['floor_price']);
    }

    public function test_settings_are_admin_only_and_save_terms(): void
    {
        $moderator = User::create(['name' => 'Модератор', 'phone' => '79990000002', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $this->actingAs($moderator)->get(Surface::Crm->url('/settings/b2b'))->assertNotFound();
        $this->actingAs($this->alfaMan)->get(Surface::Crm->url('/settings/b2b'))->assertRedirect();

        $this->actingAs($this->admin)->post(Surface::Crm->url('/settings/b2b'), ['vendor_id' => $this->t->id])->assertRedirect('/settings/b2b/'.$this->t->id);
        $this->assertSame(1, B2bTerm::where('vendor_id', $this->t->id)->count());
        $this->actingAs($this->admin)->get(Surface::Crm->url('/settings/b2b'))->assertOk()->assertSee('Т-Страхование');

        $base = Surface::Crm->url('/settings/b2b/'.$this->t->id);
        $this->actingAs($this->admin)->post($base.'/terms', ['name' => 'Buy now', 'floor_rules' => json_encode([[null, 0, 15]]), 'final_price' => '1', 'active' => '1', 'first' => '1', 'pay_days' => '3'])
            ->assertSessionHasNoErrors();
        $first = B2bTerm::defaultFor($this->t);
        $this->assertSame('Buy now', $first->name);
        $this->assertSame([[null, 0, 15]], Pricing::rulesFor($this->t->id));
        $this->actingAs($this->admin)->get($base)->assertOk()->assertSee('нет, цена окончательная')->assertSee('за 3 раб. дня');

        // Последнее показанное не скрыть и не удалить.
        $std = B2bTerm::where('vendor_id', $this->t->id)->where('name', 'Стандарт')->firstOrFail();
        $this->actingAs($this->admin)->put($base.'/terms/'.$std->id, ['name' => 'Стандарт', 'floor_rules' => json_encode([[null, 0, 0]])])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put($base.'/terms/'.$first->id, ['name' => 'Buy now', 'floor_rules' => json_encode([[null, 0, 15]])])->assertSessionHasErrors('active');
        $this->actingAs($this->admin)->delete($base.'/terms/'.$first->id)->assertSessionHasErrors('active');
        // Условие чужого вендора по адресу другого — 404.
        $this->actingAs($this->admin)->delete(Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$first->id))->assertNotFound();
    }

    public function test_employee_logins(): void
    {
        $base = Surface::Crm->url('/settings/b2b/'.$this->alfa->id);
        $this->actingAs($this->admin)->post($base.'/people', ['first_name' => 'Андрей', 'last_name' => 'Кузнецов', 'person_login' => 'alfa-andrey'])
            ->assertSessionHasNoErrors()->assertSessionHas('credentials', fn ($c) => $c['phone'] === 'alfa-andrey' && str_contains($c['url'], Surface::Partner->host()));
        $andrey = User::where('login', 'alfa-andrey')->firstOrFail();
        $this->assertTrue($andrey->isSupplier());
        $this->assertSame($this->alfa->id, $andrey->vendor_id);

        $password = session('credentials')['password'];
        $this->actingAs($this->admin)->post($base.'/people/'.$andrey->id.'/password')->assertSessionHas('credentials');
        $this->assertNotSame($password, session('credentials')['password']);

        // Чужой человек по адресу вендора — 404; закрыть вход — он больше не поставщик, открыть — снова.
        $this->actingAs($this->admin)->post(Surface::Crm->url('/settings/b2b/'.$this->t->id.'/people/'.$andrey->id.'/password'))->assertNotFound();
        $this->actingAs($this->admin)->post($base.'/people/'.$andrey->id.'/access', ['close' => 1])->assertRedirect();
        $this->assertFalse($andrey->refresh()->isSupplier());
        $this->actingAs($this->admin)->get($base)->assertOk()->assertSee('вход закрыт');
        $this->actingAs($this->admin)->post($base.'/people/'.$andrey->id.'/access', ['close' => 0])->assertRedirect();
        $this->assertTrue($andrey->refresh()->isSupplier());
    }

    public function test_old_partner_host_redirects_to_b2b(): void
    {
        $old = 'partner.'.Surface::Site->host();
        if ($old === Surface::Partner->host()) {
            $this->markTestSkipped('Хост B2B ещё прежний');
        }
        $this->get('http://'.$old.'/offers/5?q=1')->assertRedirect(Surface::Partner->url('/offers/5').'?q=1')->assertStatus(301);
        $this->assertSame(Surface::Partner, Surface::fromHost($old));
    }
}
