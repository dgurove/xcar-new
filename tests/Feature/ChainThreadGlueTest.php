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
}
