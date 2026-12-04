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
        // Номер страховая уже добавила к себе (`partner_claimed_at`): иначе на b2b его нет.
        $offer = Offer::create(['vendor_id' => $this->alfa->id, 'claim_ref' => $ref, 'brand_id' => $this->brand->id, 'model_id' => CarModel::where('brand_id', $this->brand->id)->value('id')]);
        $offer->forceFill(['partner_claimed_at' => now()])->saveQuietly();

        return $offer;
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
        // Новый вариант — с надбавками первого, в конце; «По умолчанию» — его отметка.
        $this->actingAs($this->admin)->post($base.'/terms', ['name' => 'Buy now', 'active' => '1', 'first' => '1'])
            ->assertSessionHasNoErrors();
        $first = B2bTerm::defaultFor($this->t);
        $this->assertSame('Buy now', $first->name);
        $this->assertSame(B2bTerm::where('vendor_id', $this->t->id)->where('name', 'Стандарт')->value('floor_rules'), $first->floor_rules);
        $this->actingAs($this->admin)->get($base)->assertOk()->assertSee('Без переоценок');

        // Порядок «‹ ›» — только для показа: умолчание и закупочная из писем не меняются; «По умолчанию» порядок не трогает.
        $names = fn () => B2bTerm::of($this->t)->pluck('name')->all();
        $this->assertSame(['Стандарт', 'Buy now'], $names());
        $this->actingAs($this->admin)->post($base.'/terms/'.$first->id.'/move', ['dir' => 'left'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($base.'/terms/'.$first->id.'/move', ['dir' => 'left'])->assertSessionHasNoErrors();
        $this->assertSame(['Buy now', 'Стандарт'], $names());
        $std = B2bTerm::where('vendor_id', $this->t->id)->where('name', 'Стандарт')->firstOrFail();
        $std->update(['floor_rules' => [[null, 0, 7]]]);
        $this->actingAs($this->admin)->put($base.'/terms/'.$std->id, ['name' => 'Стандарт', 'active' => '1', 'first' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['Buy now', 'Стандарт'], $names());
        $this->assertSame('Стандарт', B2bTerm::defaultFor($this->t)->name);
        $this->assertSame([[null, 0, 7]], Pricing::rulesFor($this->t->id));
        $this->actingAs($this->admin)->post($base.'/terms/'.$std->id.'/move', ['dir' => 'right'])->assertSessionHasNoErrors();
        $this->assertSame(['Buy now', 'Стандарт'], $names());
        $this->actingAs($this->admin)->post($base.'/terms/'.$std->id.'/move', ['dir' => 'up'])->assertSessionHasErrors('dir');
        $this->actingAs($this->admin)->post(Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$std->id.'/move'), ['dir' => 'left'])->assertNotFound();

        // Умолчание снимают, отмечая другой вариант: снятая галка у нынешнего — ошибка словами. Последнее показанное не скрыть и не удалить.
        $std = B2bTerm::where('vendor_id', $this->t->id)->where('name', 'Стандарт')->firstOrFail();
        $this->actingAs($this->admin)->put($base.'/terms/'.$std->id, ['name' => 'Стандарт'])->assertSessionHasErrors('first');
        $this->actingAs($this->admin)->put($base.'/terms/'.$first->id, ['name' => 'Buy now', 'active' => '1', 'first' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put($base.'/terms/'.$std->id, ['name' => 'Стандарт'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put($base.'/terms/'.$first->id, ['name' => 'Buy now'])->assertSessionHasErrors('first');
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

    /**
     * Наценка варианта (01.12.2026, начальник: «или 150к или 8 %, что меньше»): надбавка в диапазоне, «что меньше / больше» считает
     * и сервер. С 04.12.2026 диапазоны у каждого варианта свои (начальник: «добавил диапазон по одному сценарию — и он во всех»),
     * минус — скидка к оценочной («Отказные»).
     */
    public function test_ranges_are_per_variant(): void
    {
        [$std, $now] = $this->terms();
        $base = Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$now->id);
        $cell = fn (array $d) => $this->actingAs($this->admin)->put($base.'/cells', $d);

        $now->update(['floor_rules' => Pricing::RULES]);
        $cell(['range' => 0, 'kind' => 'rub', 'rub' => '100 000'])->assertSessionHasNoErrors();
        $cell(['range' => 1, 'kind' => 'both', 'rub' => '150 000', 'pct' => '8', 'pick' => 'min'])->assertSessionHasNoErrors();
        $cell(['range' => 2, 'kind' => 'pct', 'pct' => '12,5'])->assertSessionHasNoErrors();
        $rules = $now->fresh()->rules();
        $this->assertSame([[500_000, 100_000, 0], [2_000_000, 150_000, 8, 'min'], [null, 0, 12.5]], $rules);
        $this->assertSame(1_080_000, Pricing::floorFrom(1_000_000, $rules));
        $this->assertSame(1_890_000, Pricing::floorFrom(1_750_000, $rules));
        $this->assertSame('+8%', Pricing::markup(1_000_000, $rules));
        $this->assertSame(\App\Support\Money::rub(150_000).' или 8%, меньшее', Pricing::stepLabel($rules[1]));
        $cell(['range' => 1, 'kind' => 'both', 'rub' => '150 000'])->assertSessionHasErrors('rub');

        // Границы в окне диапазона, «+ Диапазон», «Убрать» — только у этого варианта; у Стандарта как было.
        $cell(['range' => 1, 'kind' => 'rub', 'rub' => '150 000', 'from' => '600 000', 'to' => '1 500 000'])->assertSessionHasNoErrors();
        $this->assertSame([[600_000, 100_000, 0], [1_500_000, 150_000, 0], [null, 0, 12.5]], $now->fresh()->rules());
        $cell(['range' => 1, 'kind' => 'rub', 'rub' => '150 000', 'from' => '600 000', 'to' => '500 000'])->assertSessionHasErrors('to');
        $cell(['range' => 2, 'kind' => 'pct', 'pct' => '12,5', 'from' => '500 000'])->assertSessionHasErrors('from');
        $cell(['range' => 1, 'kind' => 'rub', 'rub' => '150 000', 'from' => '600 000', 'to' => ''])->assertSessionHasErrors('to');
        $cell(['range' => 2, 'kind' => 'pct', 'pct' => '12,5', 'from' => '2 000 000'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($base.'/ranges')->assertSessionHasNoErrors();
        $this->assertSame([600_000, 2_000_000, 4_000_000], \App\Vendors\Actions\SaveB2bMatrix::bounds($now->fresh()));
        $this->assertSame(Pricing::RULES, $std->fresh()->rules());
        foreach ([3, 2, 1] as $i) {
            $this->actingAs($this->admin)->delete($base.'/ranges/'.$i)->assertSessionHasNoErrors();
        }
        $this->assertSame([], \App\Vendors\Actions\SaveB2bMatrix::bounds($now->fresh()));
        $this->actingAs($this->admin)->delete($base.'/ranges/0')->assertNotFound();

        // «Отказные»: одна строка, минус — закупочная ниже оценочной.
        $cell(['range' => 0, 'kind' => 'pct', 'sign' => 'minus', 'pct' => '5'])->assertSessionHasNoErrors();
        $this->assertSame([[null, 0, -5]], $now->fresh()->rules());
        $this->assertSame(950_000, Pricing::floorFrom(1_000_000, $now->fresh()->rules()));
        $this->assertSame('−5%', Pricing::markup(1_000_000, $now->fresh()->rules()));
        $cell(['range' => 0, 'kind' => 'rub', 'sign' => 'minus', 'rub' => '50 000'])->assertSessionHasNoErrors();
        $this->assertSame('−'.\App\Support\Money::rub(50_000), Pricing::stepLabel($now->fresh()->rules()[0]));
        $this->assertNull(Pricing::clean([[null, -10, 5]]));

        // Чужой вендор — 404; страница рисуется.
        $this->actingAs($this->admin)->put(Surface::Crm->url('/settings/b2b/'.$this->t->id.'/terms/'.$now->id.'/cells'), ['range' => 0, 'kind' => 'rub', 'rub' => '1'])->assertNotFound();
        $this->actingAs($this->admin)->get(Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'?v='.$now->id))->assertOk()->assertSee('Любая оценка');
    }

    /**
     * Условия варианта (01.12.2026; с 04.12.2026 у каждого варианта свой перечень, начальник: «у каждого крестик»): встроенное с
     * днями, своё с названием и значением, правка, «×» — только у этого варианта; подписи — в тегах и в снимке предложения.
     */
    public function test_conditions_per_variant(): void
    {
        [$std, $now] = $this->terms();
        $base = Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$std->id);
        $nowBase = Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$now->id);
        $add = fn (string $b, array $d) => $this->actingAs($this->admin)->post($b.'/conditions', $d);

        $add($base, ['key' => 'no_auction'])->assertSessionHasNoErrors();
        $add($base, ['key' => 'pickup_days', 'value' => '5'])->assertSessionHasNoErrors();
        $add($base, ['key' => 'binding_days', 'value' => '0'])->assertSessionHasErrors('value');
        $this->assertTrue($std->fresh()->no_auction);
        $this->assertSame(5, $std->fresh()->pickup_days);
        $this->assertFalse((bool) $now->fresh()->no_auction);

        $add($nowBase, ['key' => 'own', 'name' => 'Документы курьером'])->assertSessionHasNoErrors();
        $add($nowBase, ['key' => 'own', 'name' => 'Хранение за счёт страховой', 'value' => '30 дней'])->assertSessionHasNoErrors();
        $add($nowBase, ['key' => 'own', 'name' => ''])->assertSessionHasErrors('name');
        $this->assertSame(['без переоценок', 'оплата 3 раб. дня', 'документы курьером', 'хранение за счёт страховой 30 дней'], $now->fresh()->promiseTags());
        $this->assertSame(['документы курьером', 'хранение за счёт страховой 30 дней'], $now->fresh()->snapshot()['extras']);
        $this->assertSame([], $std->fresh()->extraLabels());

        // Правка варианта условия не стирает; чужой вендор — 404.
        $this->actingAs($this->admin)->put(Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'/terms/'.$now->id), ['name' => 'Buy now', 'active' => '1'])->assertSessionHasNoErrors();
        $this->assertCount(2, $now->fresh()->extras);
        $this->actingAs($this->admin)->put(Surface::Crm->url('/settings/b2b/'.$this->t->id.'/terms/'.$now->id.'/conditions/x0'), ['name' => 'x'])->assertNotFound();

        // Правка своего, «×» у встроенного и своего — только у этого варианта.
        $this->actingAs($this->admin)->put($nowBase.'/conditions/x0', ['name' => 'Оригиналы курьером'])->assertSessionHasNoErrors();
        $this->assertContains('оригиналы курьером', $now->fresh()->promiseTags());
        $this->actingAs($this->admin)->delete($nowBase.'/conditions/x0')->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete($nowBase.'/conditions/final_price')->assertSessionHasNoErrors();
        $this->assertSame(['оплата 3 раб. дня', 'хранение за счёт страховой 30 дней'], $now->fresh()->promiseTags());
        $this->actingAs($this->admin)->delete($nowBase.'/conditions/x9')->assertNotFound();
        $this->actingAs($this->admin)->get(Surface::Crm->url('/settings/b2b/'.$this->alfa->id.'?v='.$now->id))->assertOk()->assertSee('Хранение за счёт страховой')->assertSee('30 дней');
    }
}
