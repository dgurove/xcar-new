<?php

namespace Tests\Feature;

use App\Http\Admin\OfferController;
use App\Mail\Extraction\CodeMatcher;
use App\Offers\Actions\AutoOffer;
use App\Offers\Actions\SortUnsorted;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Tasks\Kind;
use App\Tasks\Sources\Unsorted;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «Неразобранное» (14.12.2026, владелец: «в „Из писем“ никто никогда не заходит», «задача для всех»): черновик из писем без
 * уверенности стоит только в своей вкладке, задача — у каждого сотрудника; разобрали — ушёл в свою вкладку, задачи нет. Ошибка
 * тихая: письмо снова висит, где его никто не видит, или черновик-переписка лезет в рабочие вкладки.
 */
class UnsortedMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_unsorted_draft_lives_only_in_its_tab_and_has_one_owner(): void
    {
        config(['xcar.mercure.hub' => '']);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $moder = User::create(['name' => 'Лиза', 'phone' => '79000000002', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Т-Страхование 4471']);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'AUT-26-840939']);
        $offer->forceFill(['state' => OfferState::Draft, 'unsorted_at' => now(), 'unsorted_why' => 'ответ в переписке'])->save();

        $in = fn (string $tab) => OfferController::scopeFor($tab, Offer::query(), true)->whereKey($offer->id)->exists();
        $this->assertTrue($in('unsorted'));
        foreach (['nofloor', 'unpriced', 'priced', 'legacy', 'auction'] as $tab) {
            $this->assertFalse($in($tab), "не в «{$tab}»");
        }
        $this->assertSame('Неразобранное', $offer->fresh()->crmTab($admin));

        $drafts = Unsorted::drafts();
        $this->assertCount(1, $drafts);
        $this->assertSame(Kind::Unsorted, $drafts[0]->kind);
        // Один ответственный по «Кто что делает» (27.12.2026; до того — все сотрудники сразу, и письма висели).
        \App\Tasks\TaskOwner::updateOrCreate(['kind' => Kind::Unsorted->value, 'vendor_id' => null], ['user_ids' => [$moder->id, $admin->id]]);
        $this->assertSame([$moder->id], (new \App\Tasks\Owners)->for($drafts[0]));

        app(SortUnsorted::class)($offer, $moder, archive: false);
        $offer = $offer->fresh();
        $this->assertNull($offer->unsorted_at);
        $this->assertTrue($in('nofloor'), 'разобрали — в свою вкладку по ценам');
        $this->assertSame([], Unsorted::drafts());
    }

    public function test_archive_clears_mark(): void
    {
        config(['xcar.mercure.hub' => '']);
        $moder = User::create(['name' => 'Лиза', 'phone' => '79000000002', 'roles' => [Role::Moderator], 'approved_at' => now()]);
        $offer = Offer::create(['claim_ref' => '337438/2024']);
        $offer->forceFill(['state' => OfferState::Draft, 'unsorted_at' => now()])->save();

        app(SortUnsorted::class)($offer, $moder, archive: true);
        $offer = $offer->fresh();
        $this->assertSame(OfferState::Archived, $offer->state);
        $this->assertNull($offer->unsorted_at);
    }

    public function test_unsure_reasons_and_bks_number(): void
    {
        $this->assertTrue(AutoOffer::unsure('ответ в переписке'));
        $this->assertTrue(AutoOffer::unsure('вендор не узнан'));
        $this->assertFalse(AutoOffer::unsure('письмо старше недели'));
        $this->assertFalse(AutoOffer::unsure('черновик по ней удалили руками'));
        $this->assertFalse(AutoOffer::unsure(null));
        $this->assertSame(['BKS-26-997035'], (new CodeMatcher)->findAll('RE: RE: BKS-26-997035 || 2026 TENET PLUS L6 (Х181РН761 / EDEMB31B0TE099477)'));
    }
}
