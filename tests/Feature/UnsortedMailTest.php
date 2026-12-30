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

    /** Интери → Катя → Андрей → deal@ (30.12.2026, Л4684622): вендор и номер — из самого письма, а не от того, кто переслал. */
    public function test_letter_forwarded_twice_by_staff_belongs_to_vendor(): void
    {
        // Наш адрес — ящиком: адреса сотрудников процесс помнит минуту (`Message::ownEmails`), и в общем прогоне их ещё нет.
        \App\Mail\Account::create(['slug' => 'katya', 'title' => 'Катя', 'email' => 'katya@mail.test', 'scope' => \App\Mail\Scope::Offers, 'imap_host' => 'imap.test',
            'imap_username' => 'katya@mail.test', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'katya@mail.test', 'smtp_password' => 'x']);
        \Illuminate\Support\Facades\Cache::flush();
        $vendor = Vendor::create(['name' => 'Интери 4622', 'senders' => ['interi.test']]);
        $body = "Отправлено из мобильной Почты Mail\n\n-------- Пересылаемое сообщение --------\nОт: Катя <katya@mail.test>\nКому: <andrey@mail.test>\nТема: Fwd: FW: Убыток Л4684622 ТС УАЗ\n\n"
            ."> 238 отдают\n>\n> -------- Пересылаемое сообщение --------\n> От: Тихомирова Мария <m@interi.test>\n> Кому: Катя <katya@mail.test>\n> Тема: FW: Убыток Л4684622 ТС УАЗ (Ульяновский автомобильный завод, ООО)\n> Профи Полис СЕ211650\n>\n>> Добрый день!\n>> Стоимость тс по аукциону 238 000,00. Интересна тс?";
        $fields = app(\App\Mail\Extraction\Extractor::class)->extract('Fwd[2]: FW: Убыток Л4684622 ТС УАЗ', $body, 'andrey@mail.test', now(), []);
        $this->assertSame($vendor->id, $fields['vendor_id']['value'] ?? null);
        $this->assertSame('Л4684622', $fields['code']['value'] ?? null);
        $this->assertSame(238000, $fields['floor_price']['value'] ?? null);
        $this->assertSame('Тихомирова Мария', $fields['contact_name']['value'] ?? null);
        $this->assertSame('238 отдают', \App\Mail\Extraction\QuotationStripper::forwardNote($body));
        $this->assertStringContainsString('Профи', \App\Mail\Extraction\QuotationStripper::forwardedSubject($body));
    }

    /** ИНСАЙТ (30.12.2026): в письме оценочная, закупочная — плюс 40 000; с «руб.» и без. Закупочная из записки сотрудника главнее. */
    public function test_insight_letter_gives_value_and_floor_plus_40(): void
    {
        $vendor = Vendor::firstOrCreate(['name' => 'ИНСАЙТ'], ['deal_format' => 'supplier']);
        $vendor->forceFill(['senders' => ['insight.test'], 'parser' => 'insight', 'floor_by_value' => true, 'floor_rules' => [[null, 40_000, 0]]])->save();
        \Illuminate\Support\Once::flush();
        foreach (['У нас есть максимальное предложение 810 000' => 810_000, 'максимальное предложение у нас 805 000 руб.' => 805_000, 'Максимальная ставка 975 555,00.' => 975_555] as $text => $bid) {
            $fields = app(\App\Mail\Extraction\Extractor::class)->extract('АС26К168878 Y4K8622ZXNB908883 Geely Coolray', "Добрый день!\nПрошу оценить стоимость ГОТС. {$text}\nНаходится в Москве", 'k@insight.test', now(), []);
            $this->assertSame($bid, $fields['max_bid']['value'] ?? null, $text);
            $this->assertArrayNotHasKey('floor_price', $fields, $text);
        }
        $this->assertSame(['value' => 810_000, 'floor_price' => 850_000], \App\Offers\Pricing::fromLetter($vendor->id, 0, 810_000));
        $this->assertSame(900_000, \App\Offers\Pricing::fromLetter($vendor->id, 900_000, 810_000)['floor_price']);
    }

    /** «СРОЧНО!» перед номером заказа ВСК (30.12.2026, Dongfeng 11730736 ждал в «Из писем» с 17.11). */
    public function test_vsk_order_number_after_urgent_word(): void
    {
        foreach (['СРОЧНО! 11 730 736 прием ГОТС Dongfeng О132ВА977 XD2335400P6000119', '11 730 736 прием ГОТС Dongfeng О132ВА977'] as $subject) {
            $fields = app(\App\Mail\Extraction\ParkExtractor::class)->extract($subject, 'Добрый день!', 'a@vsk.test', now());
            $this->assertSame('11730736', $fields['code']['value'] ?? null, $subject);
        }
    }

    /** Письмо без ТС кричит владельцу, пока его не разберут (30.12.2026): архив и «прочитано» не гасят, решение и привязка гасят. */
    public function test_letter_without_car_shouts_to_owner_until_decided(): void
    {
        config(['xcar.mercure.hub' => '']);
        \Illuminate\Support\Facades\Notification::fake();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-12 12:00', 'Europe/Moscow'));
        $owner = User::create(['name' => 'Дмитрий', 'phone' => '79000000003', 'roles' => [Role::Admin, Role::Owner], 'approved_at' => now()]);
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $box = \App\Mail\Account::create(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@mail.test', 'scope' => \App\Mail\Scope::Offers, 'imap_host' => 'imap.test',
            'imap_username' => 'd', 'imap_password' => 'x', 'smtp_host' => 'smtp.test', 'smtp_username' => 'd', 'smtp_password' => 'x']);
        $box->forceFill(['is_active' => true, 'synced_at' => now()->addYear()])->save();
        $letter = function (string $from, array $keys = [], ?\App\Mail\Thread $thread = null, int $files = 0) use ($box) {
            $thread ??= \App\Mail\Thread::create(['account_id' => $box->id, 'subject' => 'Фото', 'subject_normalized' => 'фото', 'participants' => [], 'last_message_at' => now(), 'messages_count' => 1]);
            $m = new \App\Mail\Message;
            $m->forceFill(['account_id' => $box->id, 'thread_id' => $thread->id, 'direction' => 'in', 'message_id' => '<'.uniqid('', true).'@t>', 'subject' => 'Фото', 'from_email' => $from, 'date_at' => now(),
                'internal_at' => now(), 'text_body' => 'Добрый день', 'parse_state' => 'parsed', 'handled_at' => now(), 'attachments_count' => $files, 'parsed' => ['keys' => $keys]])->saveQuietly();
            foreach ($keys as $key) {
                \Illuminate\Support\Facades\DB::table('mail_message_keys')->insert(['message_id' => $m->id, 'key' => $key]);
            }
            $thread->forceFill(['keys' => array_values(array_unique([...$thread->keys ?? [], ...$keys]))])->saveQuietly();

            return $thread;
        };
        $ids = fn () => array_column(array_filter(\App\Mail\Unhandled::collect(), fn ($i) => $i['kind'] === 'letter'), 'id');
        $alarm = fn () => app(\App\Mail\Actions\UnhandledAlarm::class)();

        $thread = $letter('kto@neznakomaya-sk.test');
        $letter('security@id.mail.ru');
        $this->assertSame([], $ids(), 'первые минуты тихо');
        $this->travel(6)->minutes();
        $this->assertSame([$thread->id], $ids(), 'незнакомая страховая горит, вход в почту молчит');
        $this->assertSame('free', \App\Mail\Unhandled::state(\App\Mail\Unhandled::items($owner)));
        $this->assertSame([], \App\Mail\Unhandled::items($admin));

        $this->assertSame(1, $alarm());
        $this->assertSame(0, $alarm(), 'повтор только через час');
        $this->travel(61)->minutes();
        $this->assertSame(1, $alarm());
        \Illuminate\Support\Facades\Notification::assertSentToTimes($owner, \App\Notifications\UnhandledMailNotice::class, 2);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($admin, \App\Notifications\UnhandledMailNotice::class);

        \App\Mail\Message::where('thread_id', $thread->id)->update(['is_seen' => true]);
        app(\App\Mail\Actions\ArchiveThread::class)($thread->fresh());
        $this->travel(60)->minutes();
        $this->assertSame([$thread->id], $ids(), 'архив и «прочитано» не гасят');
        $this->assertSame('locked', \App\Mail\Unhandled::state(\App\Mail\Unhandled::collect()));
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-13 03:00', 'Europe/Moscow'));
        $this->assertSame(0, $alarm(), 'ночью тихо');

        app(\App\Mail\Actions\SettleThread::class)($thread->fresh(), $owner);
        $letter('kto@neznakomaya-sk.test', [], $thread->fresh());
        $this->travel(6)->minutes();
        $this->assertSame([], $ids(), '«Не про ТС» — на всю переписку');
        $letter('kto@neznakomaya-sk.test', ['code:'.\App\Mail\Extraction\Code::key('Л4684622')], $thread->fresh());
        $this->travel(6)->minutes();
        $this->assertSame([$thread->id], $ids(), 'новый номер зажигает снова');
        $offer = Offer::create(['claim_ref' => 'Л4684622']);
        $thread->fresh()->forceFill(['offer_id' => $offer->id])->saveQuietly();
        $this->assertSame([], \App\Mail\Unhandled::collect(), 'письмо у ТС');

        $file = $letter('security@id.mail.ru', files: 1);
        $this->travel(6)->minutes();
        $this->assertSame([$file->id], $ids(), 'с вложением горит и письмо почты');
        $this->actingAs($admin)->get('http://crm.'.config('xcar.domain', 'xcar.localhost').'/live/letters')->assertNotFound();
    }
}
