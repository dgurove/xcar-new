<?php

namespace Tests\Feature;

use App\Notifications\ExclusiveEndingNotice;
use App\Notifications\OfferPublishedNotice;
use App\Offers\Actions\RemindExclusiveEnding;
use App\Offers\Bid;
use App\Offers\BidState;
use App\Offers\Estimate;
use App\Offers\EstimateState;
use App\Offers\Offer;
use App\Offers\OfferNumber;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * 19.12.2026, Hongyan 908 2612145551: Роман везде видел общий срок приёма (28.12) и думал, что у него 10 дней, а эксклюзив за оценку
 * кончился 19.12. Срок «только вам» — `Offer::onlyYouUntil`, в уведомлении о машине и напоминанием за сутки.
 */
class ExclusiveDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private Offer $offer;

    private User $roma;

    private User $other;

    private Estimate $estimate;

    protected function setUp(): void
    {
        parent::setUp();
        $vendor = Vendor::create(['name' => 'Альфа эксклюзив тест']);
        $this->roma = User::create(['name' => 'Роман Корабельников', 'phone' => '+79990000011', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->other = User::create(['name' => 'Дмитрий Макаров', 'phone' => '+79990000012', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 900000, 'asking_price' => 1170000, 'bids_close_at' => now()->addDays(9)]);
        $this->offer->forceFill(['state' => OfferState::Open, 'published_at' => now()->subDays(4), 'number' => OfferNumber::next()])->save();
        $this->estimate = Estimate::create(['offer_id' => $this->offer->id, 'user_id' => $this->roma->id, 'state' => EstimateState::Closed, 'due_at' => now()->subDays(5),
            'amount' => 930000, 'exclusive_days' => 5, 'exclusive_until' => now()->addHours(20)]);
        // Машина открыта ему — как на проде (волна «Роман сразу»): уведомление о машине уходит тому, кому она видна.
        $this->offer->viewers()->create(['user_id' => $this->roma->id, 'opens_at' => now()->subDays(4)]);
    }

    public function test_only_you_until_is_the_exclusive_not_the_intake(): void
    {
        $until = $this->offer->onlyYouUntil($this->roma);
        $this->assertNotNull($until);
        $this->assertTrue($until->equalTo($this->estimate->exclusive_until));
        $this->assertNull($this->offer->onlyYouUntil($this->other));

        // Подтвердил — остальным не откроется до решения, срок ему ни о чём.
        Bid::create(['offer_id' => $this->offer->id, 'user_id' => $this->roma->id, 'amount' => 1170000, 'state' => BidState::Active]);
        $this->assertNull($this->offer->fresh()->onlyYouUntil($this->roma));
    }

    public function test_publish_notice_names_the_exclusive_deadline(): void
    {
        $text = (new OfferPublishedNotice($this->offer))->text();
        $this->assertStringContainsString('только вам до', $text);
        $this->assertStringNotContainsString('приём подтверждений', $text);

        $this->estimate->update(['exclusive_until' => now()->subMinute()]);
        $this->assertStringContainsString('приём подтверждений до', (new OfferPublishedNotice($this->offer->fresh()))->text());
    }

    public function test_reminder_once_a_day_before_end_and_not_after_bid(): void
    {
        Notification::fake();
        app(RemindExclusiveEnding::class)();
        app(RemindExclusiveEnding::class)();
        Notification::assertSentToTimes($this->roma, ExclusiveEndingNotice::class, 1);
        Notification::assertNotSentTo($this->other, ExclusiveEndingNotice::class);

        // Уже подтвердил — не напоминаем.
        $this->estimate->update(['exclusive_reminded_at' => null]);
        Bid::create(['offer_id' => $this->offer->id, 'user_id' => $this->roma->id, 'amount' => 1170000, 'state' => BidState::Active]);
        app(RemindExclusiveEnding::class)();
        Notification::assertSentToTimes($this->roma, ExclusiveEndingNotice::class, 1);
    }

    public function test_no_reminder_while_end_is_far(): void
    {
        Notification::fake();
        $this->estimate->update(['exclusive_until' => now()->addDays(3)]);
        app(RemindExclusiveEnding::class)();
        Notification::assertNothingSent();
    }
}
