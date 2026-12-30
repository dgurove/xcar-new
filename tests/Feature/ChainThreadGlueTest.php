<?php

namespace Tests\Feature;

use App\Mail\Candidate;
use App\Mail\Chains\ChainBuilder;
use App\Mail\Message;
use App\Mail\Thread;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ветка не склеивает машины (11.12.2026): СОГАЗ годами пишет в одну ветку «осмотр» про разные машины, у каждого письма свой
 * VIN, и ветка свела шесть машин в одну цепочку — её закрыли выданной, и Nissan Qashqai не завёлся вовсе, а в июньском акте
 * его не оказалось. Тихая ошибка: машина пропадает из стоянки и из счетов.
 */
class ChainThreadGlueTest extends TestCase
{
    use RefreshDatabase;

    private int $account;

    private function letter(Thread $thread, string $subject, string $body, string $at): Message
    {
        return Message::create(['account_id' => $this->account, 'thread_id' => $thread->id, 'direction' => 'in', 'from_email' => 'agent@sogaz.ru',
            'subject' => $subject, 'text_body' => $body, 'date_at' => Carbon::parse($at)]);
    }

    public function test_a_shared_thread_does_not_glue_two_cars(): void
    {
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'storage', 'title' => 'storage', 'email' => 'storage@xcar.ru', 'scope' => 'park',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $chains = app(ChainBuilder::class);
        $a = Thread::create(['account_id' => $this->account, 'subject' => 'Направление на хранение SGZA0003092275D№0000001']);
        $b = Thread::create(['account_id' => $this->account, 'subject' => 'Направление на хранение SGZA0002282563D№0000001']);
        $inspect = Thread::create(['account_id' => $this->account, 'subject' => 'осмотр']);

        $first = $chains->attach($this->letter($a, 'Направление на хранение SGZA0003092275D№0000001, VIN SJNFBAJ11U1087413, Nissan Qashqai',
            'Добрый день. Направляю Вам заявку на хранение. VIN SJNFBAJ11U1087413', '2026-05-05 12:00'), quiet: true, files: false);
        $second = $chains->attach($this->letter($b, 'Направление на хранение SGZA0002282563D№0000001, VIN WBA11AK0007H54866, BMW 218',
            'Добрый день. Направляю Вам заявку на хранение. VIN WBA11AK0007H54866', '2026-05-06 12:00'), quiet: true, files: false);
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first->id, $second->id);

        // «осмотр» про первую — к её цепочке (по VIN), ветка «осмотр» теперь у неё.
        $chains->attach($this->letter($inspect, 'осмотр', 'Просим согласовать осмотр VIN SJNFBAJ11U1087413', '2026-06-16 10:00'), quiet: true, files: false);
        // То же «осмотр» про вторую — к её цепочке, а не в первую по ветке.
        $chains->attach($this->letter($inspect, 'осмотр', 'Просим согласовать осмотр VIN WBA11AK0007H54866', '2026-06-17 10:00'), quiet: true, files: false);

        $this->assertNotNull(Candidate::find($first->id));
        $this->assertNotNull(Candidate::find($second->id));
        $vinsOf = fn (Candidate $c) => DB::table('mail_candidate_messages as cm')->join('mail_message_keys as k', 'k.message_id', '=', 'cm.message_id')
            ->where('cm.candidate_id', $c->id)->where('k.key', 'like', 'vin:%')->distinct()->pluck('k.key')->all();
        $this->assertSame(['vin:SJNFBAJ11U1087413'], $vinsOf($first));
        $this->assertSame(['vin:WBA11AK0007H54866'], $vinsOf($second));

        // Ответ без номера и VIN — по ветке, как прежде.
        $reply = $chains->attach($this->letter($inspect, 'RE: осмотр', 'Осмотр согласован на завтра', '2026-06-18 10:00'), quiet: true, files: false);
        $this->assertNotNull($reply);
    }

    /** Ответ в той же ветке с одним VIN — к цепочке, где пока только номер убытка, а не новой цепочкой (вторая заявка на приём). */
    public function test_a_reply_with_only_vin_stays_in_the_numbered_chain(): void
    {
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'storage', 'title' => 'storage', 'email' => 'storage@xcar.ru', 'scope' => 'park',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $chains = app(ChainBuilder::class);
        $thread = Thread::create(['account_id' => $this->account, 'subject' => 'Направление на хранение SGZA0003092275D№0000001']);

        $first = $chains->attach($this->letter($thread, 'Направление на хранение SGZA0003092275D№0000001, Nissan Qashqai',
            'Добрый день. Направляю Вам заявку на хранение.', '2026-05-05 12:00'), quiet: true, files: false);
        $reply = $chains->attach($this->letter($thread, 'RE: Направление на хранение', 'VIN SJNFBAJ11U1087413, осмотр завтра', '2026-05-06 12:00'), quiet: true, files: false);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $reply?->id);
        $this->assertSame(1, Candidate::count());
    }

    /**
     * Одно письмо, два протокола торгов (30.12.2026, Совкомбанк «ОПЛАТА ТС»: Howo 526343/2026 и Geely 487414/2026 встали одним
     * черновиком «Howo Coolray» с чужой ценой, обе уже оплачены): два черновика, у каждого свои номер, VIN и цена.
     */
    public function test_one_letter_with_protocols_of_two_cars_gives_two_drafts(): void
    {
        config(['xcar.mercure.hub' => '']);
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Notification::fake();
        $protocol = fn (string $number, string $brand, string $model, string $vin, int $year, string $price) => "Протокол результатов торгов по лоту 136678\n\n"
            ."   Информация об объекте оценки                              Номер дела/убытка{$number}\n\n   Марка: {$brand}\n\n   Модель: {$model}\n\n   VIN: {$vin}\n\n"
            ."   Год выпуска: {$year}\n\n   Наивысшее предложение: {$price} руб.\n";
        $texts = [
            'howo.pdf' => $protocol("\n                                    526343/2026", 'Howo', 'АФ 579900-02', 'XD2579900T3000034', 2026, '1 144 000'),
            'geely.pdf' => $protocol(" 487414-\n                                    26", 'Geely', 'Coolray', 'L6T7852D6ND012076', 2022, '820 000'),
        ];
        $this->app->instance(\App\Mail\Extraction\AttachmentReader::class, new class($texts) implements \App\Mail\Extraction\AttachmentReader
        {
            public function __construct(private array $texts) {}

            public function read(\App\Mail\Attachment $attachment): array
            {
                return \App\Mail\Extraction\DocumentFields::extract($this->texts[$attachment->filename] ?? '');
            }
        });
        $this->account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $vendor = \App\Vendors\Vendor::firstOrCreate(['name' => 'Совкомбанк Страхование']);
        foreach (['Howo', 'Geely'] as $brand) {
            \App\Cars\Brand::firstOrCreate(['name' => $brand], ['slug' => strtolower($brand)]);
        }
        $thread = Thread::create(['account_id' => $this->account, 'subject' => 'ОПЛАТА ТС']);
        $letter = $this->letter($thread, 'ОПЛАТА ТС', "Всем привет!\nБухгалтерия требует срочной оплаты:\n526343/2026 1 144 000,00 руб. – HOWO T5G\n487414/2026 820 000,00 руб. – Geely Coolray", now()->toDateTimeString());
        $letter->forceFill(['from_email' => 'agent@sovcomins.ru'])->save();
        foreach (array_keys($texts) as $i => $name) {
            $letter->attachments()->create(['filename' => $name, 'mime' => 'application/pdf', 'size' => 1, 'is_inline' => false, 'position' => $i, 'section' => (string) ($i + 2)]);
        }

        app(ChainBuilder::class)->attach($letter->fresh(), quiet: true, files: false);
        $this->assertSame(2, Candidate::count());
        foreach (Candidate::orderBy('id')->get() as $candidate) {
            $candidate->update(['vendor_id' => $candidate->vendor_id ?? $vendor->id]);
            app(\App\Offers\Actions\AutoOffer::class)($candidate);
        }

        $rows = \App\Offers\Offer::with('car.brand')->get()->sortBy('claim_ref')->map(fn ($o) => [$o->claim_ref, $o->car->brand?->name, $o->car->vin, $o->car->year, $o->floor_price, $o->unsorted_at])->values()->all();
        $this->assertSame([['487414/2026', 'Geely', 'L6T7852D6ND012076', 2022, 820000, null], ['526343/2026', 'Howo', 'XD2579900T3000034', 2026, 1144000, null]], $rows);
    }
}
