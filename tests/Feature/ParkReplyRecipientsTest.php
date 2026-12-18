<?php

namespace Tests\Feature;

use App\Mail\Composer;
use App\Mail\Message;
use App\Mail\Thread;
use App\Mail\Threads;
use App\Mail\Twins;
use App\Park\Vehicle;
use App\Park\VehicleState;
use App\Vendors\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ответ страховой — всем участникам переписки (16.11.2026, Альфа по Skoda Rapid 0770/046/01145/26: «Почему удаляете участников
 * переписки?» — ответы с парковки уходили только написавшему). И одно письмо в двух ветках — одним блоком «Ждут ответа».
 * Ошибка молчаливая и дорогая: страховая теряет людей из переписки и жалуется.
 */
class ParkReplyRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private int $account;

    private Vehicle $car;

    private function letter(Thread $t, string $at, array $cc = ['6691111@mail.ru', 'fartushniakd@alfastrah.ru'], string $text = 'Почему удаляете участников переписки?'): Message
    {
        $m = Message::create(['account_id' => $this->account, 'thread_id' => $t->id, 'direction' => 'in', 'intent' => 'question',
            'from_email' => 'tkachenkoev@alfastrah.ru', 'subject' => $t->subject, 'date_at' => $at, 'text_body' => $text]);
        $m->addresses()->create(['kind' => 'from', 'email' => 'tkachenkoev@alfastrah.ru', 'position' => 0]);
        $m->addresses()->create(['kind' => 'to', 'email' => 'storage@xcar.ru', 'position' => 1]);
        foreach ($cc as $i => $email) {
            $m->addresses()->create(['kind' => 'cc', 'email' => $email, 'position' => 2 + $i]);
        }

        return $m;
    }

    private function setUpCar(): void
    {
        $vendor = Vendor::create(['name' => 'Альфа тест']);
        $this->car = Vehicle::create(['vendor_id' => $vendor->id, 'state' => VehicleState::Stored]);
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'storage', 'title' => 'storage', 'email' => 'storage@xcar.ru', 'scope' => 'park',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
    }

    public function test_reply_keeps_everyone_in_copy(): void
    {
        $this->setUpCar();
        $thread = Thread::create(['account_id' => $this->account, 'subject' => '0770/046/01145/26 ч.1', 'vehicle_id' => $this->car->id]);
        $reply = app(Composer::class)->reply($this->letter($thread, '2026-11-10 15:58'));

        $this->assertSame('tkachenkoev@alfastrah.ru', $reply['to']);
        $cc = array_map('trim', explode(',', $reply['cc']));
        $this->assertEqualsCanonicalizing(['6691111@mail.ru', 'fartushniakd@alfastrah.ru'], $cc);
        $this->assertNotContains('storage@xcar.ru', $cc);
        // «Только ему» — по-прежнему можно.
        $this->assertSame('', app(Composer::class)->reply($this->letter($thread, '2026-11-10 16:00'), all: false)['cc']);
    }

    /** Наш ответ ушёл без копии, страховая ответила уже без неё — копия всё равно из участников ветки. */
    public function test_lost_copy_comes_back_from_the_thread(): void
    {
        $this->setUpCar();
        $thread = Thread::create(['account_id' => $this->account, 'subject' => '0770/046/01145/26 ч.1', 'vehicle_id' => $this->car->id]);
        $this->letter($thread, '2026-11-10 15:58');
        $latest = $this->letter($thread, '2026-11-16 16:10', []);

        $reply = app(Composer::class)->reply($latest);
        $this->assertSame('tkachenkoev@alfastrah.ru', $reply['to']);
        $this->assertEqualsCanonicalizing(['6691111@mail.ru', 'fartushniakd@alfastrah.ru'], array_map('trim', explode(',', $reply['cc'])));
    }

    /**
     * Владелец 16.11.2026: заявка на приём пришла на трёх получателей, потом в другой ветке письмо только нам — акт о приёме и
     * любой ответ по машине уходят всем из заявки, а не только тому, кто написал последним.
     */
    public function test_reply_in_other_thread_keeps_intake_request_people(): void
    {
        $this->setUpCar();
        $first = Thread::create(['account_id' => $this->account, 'subject' => 'Направление на хранение', 'vehicle_id' => $this->car->id]);
        $request = $this->letter($first, '2026-11-10 15:58');
        \App\Park\Request::withoutEvents(fn () => \App\Park\Request::create(['vehicle_id' => $this->car->id, 'type' => \App\Park\RequestType::Intake, 'letter_id' => $request->id]));
        $later = Thread::create(['account_id' => $this->account, 'subject' => 'RE: Направление на хранение СРОЧНО', 'vehicle_id' => $this->car->id]);
        $onlyUs = $this->letter($later, '2026-11-12 10:00', []);

        $reply = app(Composer::class)->reply($onlyUs);
        $this->assertSame('tkachenkoev@alfastrah.ru', $reply['to']);
        $this->assertEqualsCanonicalizing(['6691111@mail.ru', 'fartushniakd@alfastrah.ru'], array_map('trim', explode(',', $reply['cc'])));
        // «Дослать фото и документы» на позднее письмо — та же копия.
        $report = \App\Park\IntakeReport::for($this->car->fresh(), $onlyUs);
        $this->assertEqualsCanonicalizing(['6691111@mail.ru', 'fartushniakd@alfastrah.ru'], array_map('trim', explode(',', $report->cc)));
    }

    /**
     * 20.11.2026, 0323/046/16269/26: заявка — в «ч.1» Ткаченко, а акт Степашкина просила в «ч.6». Отчёт о приёме отвечает в живую
     * переписку — ей, в копии — люди заявки (владелец: «пусть будут и те и те»).
     */
    public function test_intake_report_answers_latest_letter_and_keeps_request_people(): void
    {
        $this->setUpCar();
        $one = Thread::create(['account_id' => $this->account, 'subject' => '0323/046/16269/26 ч.1', 'vehicle_id' => $this->car->id]);
        $request = $this->letter($one, '2026-11-13 11:24');
        \App\Park\Request::withoutEvents(fn () => \App\Park\Request::create(['vehicle_id' => $this->car->id, 'type' => \App\Park\RequestType::Intake, 'letter_id' => $request->id]));
        $six = Thread::create(['account_id' => $this->account, 'subject' => 'RE: 0323/046/16269/26 ч.6', 'vehicle_id' => $this->car->id]);
        $ask = Message::create(['account_id' => $this->account, 'thread_id' => $six->id, 'direction' => 'in', 'intent' => 'question',
            'from_email' => 'stepashkinaap@alfastrah.ru', 'from_name' => 'Степашкина Анастасия', 'subject' => $six->subject, 'date_at' => '2026-11-19 11:37', 'text_body' => 'Прошу направить скан акта']);
        $ask->addresses()->create(['kind' => 'from', 'email' => 'stepashkinaap@alfastrah.ru', 'position' => 0]);
        $ask->addresses()->create(['kind' => 'to', 'email' => 'storage@xcar.ru', 'position' => 1]);

        $report = \App\Park\IntakeReport::for($this->car->fresh());
        $this->assertTrue($report->parent->is($ask));
        $this->assertSame('stepashkinaap@alfastrah.ru', $report->to);
        $cc = array_map('trim', explode(',', $report->cc));
        foreach (['tkachenkoev@alfastrah.ru', '6691111@mail.ru', 'fartushniakd@alfastrah.ru'] as $who) {
            $this->assertContains($who, $cc);
        }
        $this->assertNotContains('storage@xcar.ru', $cc);
        $this->assertSame('Ответ на письмо Степашкина Анастасия от 19.11', $report->basis());
    }

    public function test_same_letter_in_two_threads_is_one_waiting_block(): void
    {
        $this->setUpCar();
        $one = Thread::create(['account_id' => $this->account, 'subject' => '0770/046/01145/26 ч.1', 'vehicle_id' => $this->car->id]);
        $three = Thread::create(['account_id' => $this->account, 'subject' => '0770/046/01145/26 ч.3', 'vehicle_id' => $this->car->id]);
        $a = $this->letter($one, '2026-11-16 16:10:17');
        $b = $this->letter($three, '2026-11-16 16:10:45');
        $other = $this->letter($three, '2026-11-16 17:00', [], 'Когда заберут?');
        app(Threads::class)->refresh($one);
        app(Threads::class)->refresh($three);

        $asks = Twins::collapse(collect([$a, $b]));
        $this->assertCount(1, $asks);
        $this->assertSame($b->id, $asks->first()->id);
        $this->assertSame(2, $asks->first()->twins);
        // Другие слова — отдельный блок.
        $this->assertCount(2, Twins::collapse(collect([$a, $other])));
    }

    /** 10.12.2026: ветка «Стоянка ИП Кузнецов» склеила по теме СОГАЗ и РГС — ответ СОГАЗу не зовёт в копию РГС. */
    public function test_thread_copy_takes_only_the_authors_side(): void
    {
        $this->setUpCar();
        $thread = Thread::create(['account_id' => $this->account, 'subject' => 'Стоянка ИП Кузнецов']);
        $this->letter($thread, '2026-06-20 17:26', ['sergey_avanesov@rgs.ru'])->update(['from_email' => 'total@rgs.ru']);
        $old = $this->letter($thread, '2026-08-04 12:42', ['timoshenko.dmitry@sogaz.ru']);
        $old->update(['from_email' => 'panovaom@sogaz.ru']);
        $old->addresses()->where('kind', 'from')->update(['email' => 'panovaom@sogaz.ru']);
        $last = $this->letter($thread, '2026-12-09 18:20', []);
        $last->update(['from_email' => 'PanovaOM@sogaz.ru']);
        $last->addresses()->where('kind', 'from')->update(['email' => 'PanovaOM@sogaz.ru']);

        $this->assertSame('timoshenko.dmitry@sogaz.ru', app(Composer::class)->reply($last->refresh())['cc']);

        // Ответ на своё письмо (напоминание, сверка в ту же ветку): сторона — кому оно ушло, копия из ветки — их коллеги.
        $ours = Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'out',
            'from_email' => 'storage@xcar.ru', 'subject' => $thread->subject, 'date_at' => '2026-12-10 12:52', 'text_body' => 'Направляем на сверку']);
        $ours->addresses()->create(['kind' => 'from', 'email' => 'storage@xcar.ru', 'position' => 0]);
        $ours->addresses()->create(['kind' => 'to', 'email' => 'panovaom@sogaz.ru', 'position' => 1]);
        $reply = app(Composer::class)->reply($ours);
        $this->assertSame('panovaom@sogaz.ru', $reply['to']);
        $this->assertSame('timoshenko.dmitry@sogaz.ru', $reply['cc']);
    }

    public function test_reply_to_own_letter_goes_to_its_recipients(): void
    {
        // 04.12.2026, 0802/046/02364/26: ответ на наше «Готовы рассмотреть покупку…» ушёл «Кому: deal@xcar.ru» — нам самим.
        $this->setUpCar();
        $thread = Thread::create(['account_id' => $this->account, 'subject' => '0802/046/02364/26']);
        $ours = Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'out',
            'from_email' => 'storage@xcar.ru', 'subject' => $thread->subject, 'date_at' => '2026-12-01 15:23', 'text_body' => 'Готовы рассмотреть покупку']);
        $ours->addresses()->create(['kind' => 'from', 'email' => 'storage@xcar.ru', 'position' => 0]);
        $ours->addresses()->create(['kind' => 'to', 'email' => 'Third-Party@alfastrah.ru', 'position' => 1]);
        $ours->addresses()->create(['kind' => 'cc', 'email' => 'implementation@alfastrah.ru', 'position' => 2]);
        $ours->addresses()->create(['kind' => 'cc', 'email' => 'storage@xcar.ru', 'position' => 3]);

        $reply = app(Composer::class)->reply($ours);

        $this->assertSame('third-party@alfastrah.ru', $reply['to']);
        $cc = array_filter(array_map('trim', explode(',', $reply['cc'])));
        $this->assertSame(['implementation@alfastrah.ru'], array_values($cc));
    }
    /**
     * 18.12.2026, Knewstar 4292/046/04802/26: Альфа начала новую ветку «СРОЧНО! RE: …» без троих из прежней — письмо шага и
     * «Ответить» зовут в копию участников всех веток машины своей стороны, чужую страховую — нет.
     */
    public function test_copy_takes_people_from_every_thread_of_the_car(): void
    {
        $this->setUpCar();
        $deal = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $offer = new \App\Offers\Offer(['vendor_id' => $this->car->vendor_id]);
        $offer->save();
        $this->account = $deal;
        $old = Thread::create(['account_id' => $deal, 'subject' => '4292/046/04802/26', 'offer_id' => $offer->id]);
        $this->letter($old, '2026-12-17 10:26', ['osipovaa1@alfastrah.ru', 'kalininaam1@alfastrah.ru']);
        // Наше письмо, где сотрудник дописал коллегу руками, а тот не отвечал.
        $ours = Message::create(['account_id' => $deal, 'thread_id' => $old->id, 'direction' => 'out',
            'from_email' => 'deal@xcar.ru', 'subject' => $old->subject, 'date_at' => '2026-12-17 11:00', 'text_body' => 'Вывезем']);
        $ours->addresses()->create(['kind' => 'to', 'email' => 'tkachenkoev@alfastrah.ru', 'position' => 0]);
        $ours->addresses()->create(['kind' => 'cc', 'email' => 'pavlovdm@alfastrah.ru', 'position' => 1]);
        // Чужая страховая в ветке другого дела не той стороны.
        $other = $this->letter($old, '2026-12-17 12:00', ['someone@sogaz.ru']);
        $other->update(['from_email' => 'panovaom@sogaz.ru']);

        $new = Thread::create(['account_id' => $deal, 'subject' => 'СРОЧНО! RE: 4292/046/04802/26', 'offer_id' => $offer->id]);
        $latest = $this->letter($new, '2026-12-18 11:19', ['implementation@alfastrah.ru']);

        $reply = app(Composer::class)->reply($latest);
        $this->assertSame('tkachenkoev@alfastrah.ru', $reply['to']);
        $cc = array_map('trim', explode(',', $reply['cc']));
        $this->assertEqualsCanonicalizing(['implementation@alfastrah.ru', 'osipovaa1@alfastrah.ru', 'kalininaam1@alfastrah.ru', 'pavlovdm@alfastrah.ru'], $cc);

        // Письмо шага с адресатом «Реализации» — те же люди, написавший уходит в копию.
        $step = app(Composer::class)->readdress(app(Composer::class)->replyWith($latest, $latest->account, null, ['to' => 'implementation@alfastrah.ru']), 'implementation@alfastrah.ru');
        $this->assertSame('implementation@alfastrah.ru', $step['to']);
        $this->assertEqualsCanonicalizing(['tkachenkoev@alfastrah.ru', 'osipovaa1@alfastrah.ru', 'kalininaam1@alfastrah.ru', 'pavlovdm@alfastrah.ru'],
            array_map('trim', explode(',', $step['cc'])));
    }

    /** Письмо шага ответом на наше письмо (поставщик ещё не писал): «Кому» — из шаблона, прежний адресат — в копии. */
    public function test_step_letter_on_own_letter_keeps_its_recipient(): void
    {
        $this->setUpCar();
        $thread = Thread::create(['account_id' => $this->account, 'subject' => '0802/046/02364/26']);
        $ours = Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'out',
            'from_email' => 'storage@xcar.ru', 'subject' => $thread->subject, 'date_at' => '2026-12-01 15:23', 'text_body' => 'Готовы рассмотреть покупку']);
        $ours->addresses()->create(['kind' => 'to', 'email' => 'volokhovama@alfastrah.ru', 'position' => 0]);
        $ours->addresses()->create(['kind' => 'cc', 'email' => 'third-party@alfastrah.ru', 'position' => 1]);

        $data = app(Composer::class)->replyWith($ours, $ours->account, null, ['to' => 'implementation@alfastrah.ru']);
        $this->assertSame('implementation@alfastrah.ru', $data['to']);
        $this->assertEqualsCanonicalizing(['volokhovama@alfastrah.ru', 'third-party@alfastrah.ru'], array_map('trim', explode(',', $data['cc'])));
    }
}
