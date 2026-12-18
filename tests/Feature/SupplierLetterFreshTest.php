<?php

namespace Tests\Feature;

use App\Http\Admin\OfferController;
use App\Mail\Message;
use App\Mail\Scope;
use App\Mail\SpamRescue;
use App\Mail\Thread;
use App\Offers\Bid;
use App\Offers\BidState;
use App\Offers\Offer;
use App\Offers\OfferNumber;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 18.12.2026, Haval 2610212516: Т-Страхование прислала новый лот по машине с подтверждением от 29.10, письмо mail.ru положил в «Спам»,
 * к нам оно пришло через двое суток, и в «Есть подтверждения» → «Новые» машина не загорелась.
 */
class SupplierLetterFreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_spam_rescue_moves_only_supplier_letters(): void
    {
        Vendor::create(['name' => 'Т-Страхование тест', 'senders' => ['tinsurance.ru']]);
        $headers = [
            11 => "From: =?utf-8?B?0JDRgNGC0YPRgA==?=\r\n <ar.a.antonov@TInsurance.ru>\r\nSubject: AUT-26-1027820\r\n",
            12 => "From: Promo <news@shop.example>\r\nSubject: Скидки\r\n",
            13 => "Subject: без отправителя\r\n",
        ];

        $this->assertSame([11], SpamRescue::suppliers($headers, Scope::Offers));
        $this->assertSame('ar.a.antonov@tinsurance.ru', SpamRescue::sender($headers[11]));
    }

    public function test_supplier_letter_makes_old_bid_offer_fresh(): void
    {
        $vendor = Vendor::create(['name' => 'Т-Страхование тест', 'senders' => ['tinsurance.ru']]);
        $manager = User::create(['name' => 'Роман', 'phone' => '+79990000001', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $offer = Offer::create(['vendor_id' => $vendor->id, 'floor_price' => 520000, 'asking_price' => 620000, 'bids_close_at' => now()->subDays(40)]);
        $offer->forceFill(['state' => OfferState::Open, 'published_at' => now()->subDays(50), 'number' => OfferNumber::next()])->save();
        $bid = Bid::create(['offer_id' => $offer->id, 'user_id' => $manager->id, 'amount' => 620000, 'state' => BidState::Active]);
        $bid->forceFill(['created_at' => now()->subDays(50)])->save();

        $fresh = fn () => (new ReflectionMethod(OfferController::class, 'fresh'))->invoke(null, Offer::query(), 'bids')->pluck('offers.id')->all();
        $this->assertSame([], $fresh(), 'старое подтверждение — не новое');

        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $thread = Thread::create(['account_id' => $account, 'subject' => 'AUT-26-1027820', 'offer_id' => $offer->id]);
        // Письмо от 16.12, а к нам — только что (лежало в «Спаме»): новое.
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'ar.a.antonov@tinsurance.ru',
            'subject' => 'AUT-26-1027820', 'text_body' => 'Предлагаем принять участие в оценке ТС.', 'date_at' => now()->subDays(2)]);
        $this->assertSame([$offer->id], $fresh());

        // Наше письмо и пришедшее давно — не в счёт.
        DB::table('mail_messages')->update(['created_at' => now()->subDays(2)]);
        Message::create(['account_id' => $account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => $manager->email ?? 'nobody@xcar.ru',
            'subject' => 'Re', 'text_body' => 'x', 'date_at' => now()]);
        User::whereKey($manager->id)->update(['email' => 'nobody@xcar.ru']);
        $this->assertSame([], $fresh());
    }
}
