<?php

namespace Tests\Feature;

use App\Mail\Message;
use App\Offers\Actions\ReviveClosed;
use App\Offers\Offer;
use App\Offers\OfferState;
use App\Users\Role;
use App\Users\User;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Письмо поставщика по машине из «Без подтверждений» возвращает её в «Заполнить цену продажи» (18.11.2026, AUT-26-1013306:
 * письмо «Предлагаем принять участие в оценке ТС» легло к машине, а она лежала в «Без подтверждений», и его не увидели).
 */
class ReviveClosedTest extends TestCase
{
    use RefreshDatabase;

    private Offer $offer;

    private int $account;

    protected function setUp(): void
    {
        parent::setUp();
        config(['xcar.mercure.hub' => '']);
        User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $vendor = Vendor::create(['name' => 'Т-Страхование тест']);
        $this->offer = Offer::create(['vendor_id' => $vendor->id, 'claim_ref' => 'AUT-26-1013306', 'floor_price' => 877883, 'asking_price' => 1030000]);
        $this->offer->forceFill(['state' => OfferState::Draft, 'published_at' => now()->subDays(12), 'intake_closed_at' => now()->subDays(9)])->save();
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'offer', 'title' => 'offer', 'email' => 'offer@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
    }

    private function letter(string $direction, $at): Message
    {
        return Message::create(['account_id' => $this->account, 'direction' => $direction, 'from_email' => $direction === 'in' ? 'm.kardysheva@tinsurance.ru' : 'offer@xcar.ru',
            'subject' => 'AUT-26-1013306_2024 GAC GS3', 'date_at' => $at, 'parsed' => ['own_text' => 'Предлагаем принять участие в оценке ТС']]);
    }

    public function test_supplier_letter_after_close_revives_into_unpriced(): void
    {
        // Письмо до закрытия приёма и наше письмо — не будят.
        ReviveClosed::onLetter($this->offer->fresh(), $this->letter('in', now()->subDays(10)));
        ReviveClosed::onLetter($this->offer->fresh(), $this->letter('out', now()));
        $this->assertNotNull($this->offer->fresh()->intake_closed_at);

        ReviveClosed::onLetter($this->offer->fresh(), $letter = $this->letter('in', now()));
        $offer = $this->offer->fresh();
        $this->assertNull($offer->intake_closed_at);
        $this->assertNull($offer->asking_price, 'в «Заполнить цену продажи»');
        $this->assertSame(877883, $offer->floor_price);
        $was = $offer->revival();
        $this->assertSame([1030000, 0, $letter->id], [$was['asking'], $was['bids'], $was['letter']->id]);
        $this->assertTrue($offer->events()->where('type', 'updated')->get()->contains(fn ($e) => str_contains(preg_replace('/\s+/u', ' ', $e->text()), 'цена продажи 1 030 000')), 'цена — в «Истории»');

        // Второе письмо — уже не «Без подтверждений»: ничего не трогает.
        ReviveClosed::onLetter($offer, $this->letter('in', now()));
        $this->assertSame(1, $offer->events()->where('type', 'revived')->count());
    }

    /**
     * После приёма без подтверждений сотрудник вносит за менеджера подтверждение и интерес (13.12.2026, владелец по Camry 2611294752:
     * «не понимаю, куда нажимать»): кнопки в плашке «Без подтверждений», подтверждение потом принимается в сделку.
     */
    public function test_staff_enters_bid_and_interest_after_close(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $admin = User::where('phone', '79000000001')->firstOrFail();
        $manager = User::create(['name' => 'Роман Корабельников', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $offer = $this->offer->fresh();
        $this->assertTrue(\App\Offers\Actions\ReturnToSale::unsold($offer));
        $this->assertTrue($offer->takesStaffEntries());

        $page = $this->actingAs($admin)->get(\App\Support\Surface::Crm->url('/offers/'.$offer->number))->assertOk();
        // Шторка «Внести подтверждение» приходит фоном (`DeferredSheets`), на странице — кнопка «+ Подтверждение».
        $page->assertSee('Без подтверждений')->assertSee('Подтверждение')->assertSee('Интерес');

        $bid = app(\App\Offers\Actions\PlaceBidFor::class)($offer, $manager, $admin, 1000000);
        $interest = app(\App\Offers\Actions\RegisterInterest::class)($offer->fresh(), $manager, null, $admin);
        $this->assertSame($manager->id, $interest->user_id);
        // Менеджер сам после закрытия приёма интерес не отмечает — только пока машина принимает.
        try {
            app(\App\Offers\Actions\RegisterInterest::class)($offer->fresh(), User::create(['name' => 'Иван Орлов', 'phone' => '79000000003', 'roles' => [Role::Manager], 'approved_at' => now()]));
            $this->fail('менеджер сам отметил интерес после закрытия приёма');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        $deal = app(\App\Offers\Actions\Give::class)(\App\Offers\Giving::bid($bid->fresh()), $admin);
        $this->assertSame($manager->id, $deal->buyer_id);
        $this->assertSame(OfferState::Sold, $offer->fresh()->state);
    }

    private function thread(): \App\Mail\Thread
    {
        return \App\Mail\Thread::create(['account_id' => $this->account, 'subject' => 'AUT-26-1013306', 'last_message_at' => now()]);
    }

    private function archive(): Offer
    {
        return app(\App\Offers\Actions\ChangeOfferState::class)($this->offer->fresh(), OfferState::Archived, null);
    }

    /** Из архива — тоже (27.12.2026, владелец: «если по ней пришло письмо, пусть обязательно достаётся из архива»). */
    public function test_supplier_letter_brings_unsold_back_from_archive(): void
    {
        $this->assertNotNull($this->archive()->unsold_closed_at);
        // Автоответ и наше письмо — не будят.
        $auto = $this->letter('in', now());
        $auto->update(['intent' => 'auto']);
        ReviveClosed::onLetter($this->offer->fresh(), $auto);
        ReviveClosed::onLetter($this->offer->fresh(), $this->letter('out', now()));
        $this->assertSame(OfferState::Archived, $this->offer->fresh()->state);

        ReviveClosed::onLetter($this->offer->fresh(), $letter = $this->letter('in', now()));
        $offer = $this->offer->fresh();
        $this->assertSame([OfferState::Draft, null, null, null], [$offer->state, $offer->asking_price, $offer->intake_closed_at, $offer->unsold_closed_at]);
        $was = $offer->revival();
        $this->assertSame([1030000, $letter->id], [$was['asking'], $was['letter']->id]);
        $this->assertTrue(Offer::whereKey($offer->id)->whereRaw(Offer::REVIVED_SQL)->exists(), 'красный «!» в строке');
    }

    /** Письмо легло новой веткой (по номеру или руками) — возвращает привязка. */
    public function test_linking_thread_brings_back_from_archive(): void
    {
        $this->archive();
        $thread = $this->thread();
        $this->letter('in', now()->subDays(11))->update(['thread_id' => $thread->id]);
        app(\App\Mail\Actions\LinkThread::class)($thread, $this->offer->fresh(), files: false);
        $this->assertSame(OfferState::Archived, $this->offer->fresh()->state, 'письмо до конца приёма');

        $new = $this->thread();
        $this->letter('in', now())->update(['thread_id' => $new->id]);
        app(\App\Mail\Actions\LinkThread::class)($new, $this->offer->fresh(), files: false);
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);
    }

    /** Отказались сами — «принято» от поставщика машину не возвращает. */
    public function test_letter_does_not_revive_other_archive(): void
    {
        $this->offer->forceFill(['intake_closed_at' => null])->save();
        $this->assertNull($this->archive()->unsold_closed_at);
        ReviveClosed::onLetter($this->offer->fresh(), $this->letter('in', now()));
        $this->assertSame(OfferState::Archived, $this->offer->fresh()->state);
    }

    /** «Без подтверждений» уходят в архив сами: 14 дней без писем (27.12.2026); что терять нельзя — остаётся. */
    public function test_unsold_goes_to_archive_after_two_weeks_without_letters(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $run = fn () => app(\App\Offers\Actions\ArchiveUnsold::class)();
        $close = fn (int $days) => $this->offer->forceFill(['intake_closed_at' => now()->subDays($days)])->save();
        $close(13);
        $this->assertSame(0, $run());
        $close(15);
        // Свежее письмо в ветке — рано.
        $thread = $this->thread();
        $thread->update(['offer_id' => $this->offer->id]);
        $letter = $this->letter('in', now()->subDays(3));
        $letter->update(['thread_id' => $thread->id]);
        $this->assertSame(0, $run());
        $letter->update(['date_at' => now()->subDays(20)]);
        // Вывоз от владельца идёт — остаётся.
        $trip = \App\Logistics\Transport::create(['car_id' => $this->offer->car_id, 'origin' => 'sale', 'kind' => 'pickup', 'state' => 'new']);
        $this->assertSame(0, $run());
        $trip->update(['state' => 'cancelled']);
        // Вендор, чьи машины вывозим все, — тоже.
        $this->offer->vendor->update(['pickup_on_arrival' => true]);
        $this->assertSame(0, $run());
        $this->offer->vendor->update(['pickup_on_arrival' => false]);

        // Поставщик ещё держит цену, менеджер только что заинтересовался — тоже остаётся.
        $this->offer->forceFill(['binding_until' => now()->addDays(10)])->save();
        $this->assertSame(0, $run());
        $this->offer->forceFill(['binding_until' => now()->subDay()])->save();
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $interest = app(\App\Offers\Actions\RegisterInterest::class)($this->offer->fresh(), $manager, null, User::where('phone', '79000000001')->first());
        $this->assertSame(0, $run());
        DB::table('interests')->where('id', $interest->id)->update(['created_at' => now()->subDays(20)]);

        $this->assertSame(1, $run());
        $offer = $this->offer->fresh();
        $this->assertSame(OfferState::Archived, $offer->state);
        $this->assertNotNull($offer->unsold_closed_at);
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->assertSame(0, DB::table('mail_messages')->where('direction', 'out')->count(), 'поставщику не пишем');

        ReviveClosed::onLetter($offer, $this->letter('in', now()));
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);
    }

    /** Письмо только с госномером (ТИТ без номеров убытка) — тоже к архивной машине; команда видит и архив. */
    public function test_plate_letter_and_command_reach_archive(): void
    {
        $this->offer->car->update(['plate' => 'Х139КН750']);
        $this->archive();
        $thread = $this->thread();
        $letter = $this->letter('in', now());
        $letter->update(['thread_id' => $thread->id, 'subject' => 'Годные остатки Volkswagen Amarok Х139КН750', 'parsed' => ['own_text' => 'Цена актуальна', 'keys' => ['plate:'.\App\Mail\Extraction\Patterns::plateKey('Х139КН750')]]]);
        $this->assertSame($this->offer->id, app(\App\Mail\Actions\LinkThread::class)->auto($letter->fresh())?->id);
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);

        $this->offer->fresh()->forceFill(['state' => OfferState::Archived, 'unsold_closed_at' => now()->subDay()])->save();
        $this->artisan('offers:revive-closed --apply')->assertSuccessful();
        $this->assertSame(OfferState::Draft, $this->offer->fresh()->state);
    }

    /** Поставщик отказал, а потом «готова к передаче» — громко; «принято» — нет (27.12.2026, Granta 917590/2026). */
    public function test_supplier_back_after_decline(): void
    {
        $manager = User::create(['name' => 'Роман', 'phone' => '79000000002', 'roles' => [Role::Manager], 'approved_at' => now()]);
        $this->offer->forceFill(['state' => OfferState::Cancelled, 'intake_closed_at' => null])->save();
        (new \App\Offers\Deal)->forceFill(['offer_id' => $this->offer->id, 'buyer_id' => $manager->id, 'close_reason' => 'supplier', 'closed_at' => now()->subDay(), 'cancelled_at' => now()->subDay()])->save();
        $says = function (string $text) {
            $m = $this->letter('in', now());
            $m->update(['text_body' => $text, 'parsed' => ['own_text' => $text]]);

            return \App\Offers\SupplierBack::says($this->offer->fresh(), $m->fresh());
        };
        $this->assertTrue($says('Катя, привет! Тут готова к передаче ТС - 8-965-795-64-82 Анна'));
        $this->assertFalse($says('Принято, спасибо'));
        $this->assertFalse($says('Неактуально, ТС готово к передаче другому покупателю'));
    }
}
