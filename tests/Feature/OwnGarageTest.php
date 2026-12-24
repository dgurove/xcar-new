<?php

namespace Tests\Feature;

use App\Offers\Deal;
use App\Offers\Offer;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use App\Workflow\Actions\EnterStage;
use App\Workflow\Actions\StartRoute;
use App\Workflow\Actions\TakeExit;
use App\Workflow\Actor;
use App\Workflow\Actions\ApplyPreset;
use App\Workflow\Position;
use App\Workflow\Preset;
use App\Workflow\Stage;
use App\Workflow\Track;
use App\Workflow\WaitsFor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Гараж «Себе» без менеджера (13.12.2026, владелец по AUT-26-788432: «кнопка „Спросить у менеджера“ — а у кого спрашивать», «и так
 * во многом»). Молча и дорого: сделка вставала на шаги менеджера, которых никто не мог пройти.
 */
class OwnGarageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private function own(Preset $preset, string $vendor, string $start): array
    {
        Notification::fake();
        config(['xcar.mercure.hub' => '']);
        $this->admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $v = Vendor::create(['name' => $vendor]);
        app(ApplyPreset::class)($v->workflowOrNew(Track::Sale), $preset);
        $offer = app(StartRoute::class)(Offer::create(['vendor_id' => $v->id, 'floor_price' => 500000, 'asking_price' => 650000])->fresh(), $this->admin, Track::Sale)->fresh();
        $this->actingAs($this->admin)->post('http://crm.xcar.localhost/offers/'.$offer->number.'/give', [
            'to' => 'garage', 'whom' => 'self', 'where' => 'owner',
        ])->assertSessionHasNoErrors();
        $deal = Deal::where('offer_id', $offer->id)->firstOrFail();
        $this->assertTrue($deal->noManager());
        // С того шага, что сотрудник проходит перед согласием.
        app(EnterStage::class)($offer->fresh(), $this->stage($offer, $start));

        return [$offer->fresh(), $deal->fresh()];
    }

    private function stage(Offer $offer, string $name): Stage
    {
        return Stage::where('workflow_id', $offer->vendor->workflow(Track::Sale)->id)->where('name', $name)->firstOrFail();
    }

    private function position(Offer $offer): Position
    {
        return Position::where('offer_id', $offer->id)->where('track', Track::Sale)->with('stage')->firstOrFail();
    }

    private function press(Offer $offer, Deal $deal, string $label): void
    {
        $exit = $this->position($offer)->stage->exitsFor(Actor::Staff, $deal)->first(fn ($x) => mb_strtolower($x->label) === mb_strtolower($label));
        $this->assertNotNull($exit, '«'.$label.'» у сотрудника на «'.$this->position($offer)->stage->name.'»');
        app(TakeExit::class)($offer->fresh(), $exit, Actor::Staff, $this->admin);
    }

    public function test_tbank_own_garage_has_no_manager_steps(): void
    {
        [$offer, $deal] = $this->own(Preset::TBank, 'Т-Страхование тест', 'Ждём письмо поставщика');
        // «Спросить менеджера» нет — исход своими словами.
        $page = $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk();
        $page->assertDontSee('Спросить менеджера');
        $this->assertNotSame('ask-consent', $this->position($offer)->setRelation('offer', $offer)->setRelation('deal', $deal)->todo()['key'] ?? null);

        // Письмо пришло — согласие проходит само, дальше письмо о покупке.
        $this->press($offer, $deal, 'Письмо поставщика пришло');
        $this->assertSame('Письмо о покупке', $this->position($offer)->stage->name);
        $this->supplierTold($offer);
        $this->press($offer, $deal, 'Поставщик согласовал');

        // Шаги менеджера — наш ход, ответы жмёт сотрудник.
        $this->assertSame('Связаться с владельцем', $this->position($offer)->stage->name);
        $this->assertSame(WaitsFor::Us, $this->position($offer)->waitsFor());
        $this->press($offer, $deal, 'Связался с владельцем');
        $this->assertSame(WaitsFor::Us, $this->position($offer)->waitsFor());
        $this->assertSame('Забрать автомобиль', $this->position($offer)->stage->name);
        $this->assertContains('Автомобиль у нас', $this->position($offer)->stage->exitsFor(Actor::Staff, $deal)->map(fn ($x) => $x->shownLabel($deal))->all());
        $this->press($offer, $deal, 'Автомобиль передан');
        $this->assertSame('Подписанный договор', $this->position($offer)->stage->name);
        $page = $this->actingAs($this->admin)->get('http://crm.xcar.localhost/offers/'.$offer->number)->assertOk();
        $page->assertDontSee('Напомнить менеджеру')->assertDontSee('за менеджера');

        // Подбора у своего гаража нет — «Оплата подбора» и проверка проходят сами.
        $this->press($offer, $deal, 'Договор приложен');
        $this->assertNotContains($this->position($offer)->stage->name, ['Оплата подбора', 'Проверка оплаты подбора']);
    }

    public function test_alfa_own_garage_goes_garage_branch_by_itself(): void
    {
        [$offer, $deal] = $this->own(Preset::Alfa, 'Альфа тест', 'Письмо о покупке');
        $this->supplierTold($offer);
        $this->press($offer, $deal, 'Поставщик согласовал');
        $this->assertSame('Подтверждение покупки, в гараж', $this->position($offer)->stage->name);
    }
}
