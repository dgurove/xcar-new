<?php

namespace Tests\Feature;

use App\Garage\CarState;
use App\Http\Middleware\TouchSeen;
use App\Offers\Actions\AcceptBid;
use App\Offers\Actions\PlaceBid;
use App\Offers\BidKind;
use App\Offers\DealScheme;
use App\Offers\DealTabs;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Offers\Reprice;
use App\Offers\Warnings;
use App\Support\Money;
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
 * Переоценка гаражной и модератор (07.12.2026, владелец по 653253/2026: переоценка 594 762 → 433 200 от 28.10 сорок дней ждала в
 * «Гараже», Андрей её не видел, а Алина не могла ни разобрать её, ни выставить счёт ниже прежней закупочной): гаражная, что продаётся
 * из гаража, с ждущей переоценкой — и во вкладке «Переоценка»; модератор разбирает её сам, с предупреждением `Warnings::repriceStaff`;
 * шторка денег говорит, что держит переоценка.
 */
class RepriceModeratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_garage_reprice_is_in_tab_and_moderator_applies_it(): void
    {
        Storage::fake('private');
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей Кузнецов', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $moderator = User::create(['name' => 'Алина Ходасевич', 'phone' => '79000000003', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $manager = User::create(['name' => 'Владислав Митрофанов', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Совкомбанк тест', 'deal_format' => 'commission']);
        app(ApplyPreset::class)($vendor->workflowOrNew(Track::Sale), Preset::Sovcombank);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 594762, 'asking_price' => 700000, 'garage_allowed' => true, 'bids_close_at' => now()->addDay()]);
        $offer->forceFill(['state' => OfferState::Open])->save();
        $offer->viewers()->create(['user_id' => $manager->id, 'opens_at' => now()]);
        $stage = fn (string $name) => Stage::where('workflow_id', $vendor->fresh()->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
        app(EnterStage::class)($offer, $stage('Приём подтверждений'));
        $deal = app(AcceptBid::class)(app(PlaceBid::class)($offer->fresh(), $manager, null, kind: BidKind::Garage), $admin, scheme: DealScheme::Prime);
        // Как 653253/2026: покупатель не «потом», машина в гараже на продаже, сделка на шаге оплаты.
        $deal->forceFill(['buyer_later' => false])->save();
        $deal->garageCar->update(['state' => CarState::Selling]);
        app(EnterStage::class)($offer->fresh(), $stage('Оплата счёта'));
        $deal = $deal->fresh();
        $this->assertTrue($deal->sellsFromGarage());
        $this->assertSame(594762, (int) $deal->cost);
        $reprice = Reprice::create(['offer_id' => $offer->id, 'from_price' => 594762, 'to_price' => 433200, 'source' => 'manual', 'state' => Reprice::PENDING]);

        // Вкладка «Переоценка» — у Андрея она теперь есть.
        $this->assertSame('reprice', DealTabs::compute()[$offer->id][0] ?? null);

        // Сумма ниже прежней закупочной — сказать, что держит переоценка.
        $money = fn (string $sum) => $this->withoutMiddleware(TouchSeen::class)->actingAs($moderator)
            ->put('http://crm.xcar.localhost/work/deals/'.$deal->id.'/money', ['sum' => $sum, 'commission' => '0', 'reward_in_sum' => '0']);
        $money('500 000')->assertSessionHasErrors(['sum' => 'Счёт '.Money::rub(500000).' меньше закупочной '.Money::rub(594762).'. Сначала разобрать переоценку: '.Money::rub(433200)]);

        // Модератор видит шаг с решениями и предупреждение.
        $page = $this->withoutMiddleware(TouchSeen::class)->actingAs($moderator)->get('http://crm.xcar.localhost/offers/'.$offer->fresh()->number)->assertOk()->getContent();
        $this->assertStringContainsString('Применить переоценку', $page);
        $this->assertStringContainsString(e(Warnings::repriceStaff()), $page);
        $this->assertStringNotContainsString('решает администратор', $page);
        $this->assertStringContainsString('решает Андрей Кузнецов', Warnings::repriceStaff());

        // Менеджеру — нет.
        $this->withoutMiddleware(TouchSeen::class)->actingAs($manager)->post('http://crm.xcar.localhost/offers/'.$offer->fresh()->number.'/reprices/'.$reprice->id, ['price' => '433 200', 'deal' => 'update'])
            ->assertForbidden();

        // Модератор применяет «Обновить» — закупочная сделки новая, сумма проходит.
        $this->withoutMiddleware(TouchSeen::class)->actingAs($moderator)->post('http://crm.xcar.localhost/offers/'.$offer->fresh()->number.'/reprices/'.$reprice->id, ['price' => '433 200', 'deal' => 'update'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Reprice::APPLIED, $reprice->fresh()->state);
        $this->assertSame(433200, (int) $deal->fresh()->cost);
        $money('500 000')->assertSessionHasNoErrors();

        // Выбор по сделке — сменить потом (`SwitchRepriceCost`): «Как было» — менеджеру прежняя, поставщику новая; и обратно.
        $deal = $deal->fresh();
        $this->assertSame([594762, 433200], array_slice(\App\Offers\Actions\SwitchRepriceCost::for($deal), 1));
        $switch = fn (string $choice) => $this->withoutMiddleware(TouchSeen::class)->actingAs($moderator)
            ->post('http://crm.xcar.localhost/work/deals/'.$deal->id.'/reprice-cost', ['choice' => $choice])->assertSessionHasNoErrors();
        $switch('keep');
        $this->assertSame(594762, (int) $deal->fresh()->cost);
        $this->assertSame(433200, (int) $deal->fresh()->supplier_cost);
        $switch('update');
        $this->assertSame(433200, (int) $deal->fresh()->cost);
        $this->assertNull($deal->fresh()->supplier_cost);
        $crm = $this->withoutMiddleware(TouchSeen::class)->actingAs($moderator)->get('http://crm.xcar.localhost/offers/'.$offer->fresh()->number)->getContent();
        $this->assertStringContainsString('После переоценки', $crm);

        // Менеджеру закупочной нет нигде (единый счёт ПРАЙМ, `Deal::hidesCost`): ни в гараже, ни в «Сделках», ни вопросом переоценки.
        $this->assertTrue($deal->fresh()->hidesCost());
        $this->assertNull(\App\Offers\RepriceAsk::shownFor($manager, $deal->fresh(), $offer->fresh(), 594762, 433200));
        $site = fn (string $url) => $this->withoutMiddleware(TouchSeen::class)->actingAs($manager)->get('http://xcar.localhost'.$url)->assertOk()->getContent();
        foreach (['/garage/cars/'.$offer->fresh()->number, '/garage', '/deals'] as $url) {
            $html = $site($url);
            $this->assertStringNotContainsString('Закупочная', $html, $url);
            $this->assertStringNotContainsString(Money::nums(433200), $html, $url);
            $this->assertStringNotContainsString('sell-split-cost', $html, $url);
        }
        // Продана, вознаграждение назначили мы — «Стоимость ТС» (ТС + подбор), а не «К оплате XCAR» от закупочной.
        $this->assertStringContainsString('Стоимость ТС', $site('/garage/cars/'.$offer->fresh()->number));
    }
}
