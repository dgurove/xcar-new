<?php

namespace Tests\Feature;

use App\Mail\Account;
use App\Mail\Actions\DropFailed;
use App\Mail\Events\MessageFailed;
use App\Mail\Events\MessageSent;
use App\Mail\Jobs\SaveSentCopy;
use App\Mail\Jobs\SendMessage;
use App\Mail\Message;
use App\Mail\SendError;
use App\Support\Surface;
use App\Users\Role;
use App\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;
use Throwable;

/**
 * «Отправить» ждёт настоящей отправки в редакторе (15.11.2026, начальник не был уверен, что письмо ушло): редактор узнаёт
 * ответ `messages/{id}/sent` с `X-Compose-Send` и ждёт `send_state = sent` по базе; «не ушло» — причиной словами, повторная
 * отправка заменяет неудачное письмо (`DropFailed`). Без заголовка — прежний ответ окна.
 */
class MailSendWaitTest extends TestCase
{
    use RefreshDatabase;

    public function test_state_follows_database_and_failure_is_in_words(): void
    {
        $admin = User::create(['name' => 'Андрей', 'phone' => '79000000001', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $account = DB::table('mail_accounts')->insertGetId(['slug' => 'deal', 'title' => 'deal', 'email' => 'deal@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x']);
        $message = Message::create(['account_id' => $account, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'subject' => 'AUT-26-920056',
            'send_state' => 'queued', 'created_by' => $admin->id, 'date_at' => now()]);

        $this->actingAs($admin)->get(Surface::Crm->url("/work/mail/messages/{$message->id}/sent"), ['X-Compose-Send' => '1'])
            ->assertOk()->assertJson(['id' => $message->id, 'state' => 'queued']);
        $this->actingAs($admin)->get(Surface::Crm->url("/work/mail/messages/{$message->id}/sent?then=close"))
            ->assertRedirect(Surface::Crm->url("/work/mail/{$message->thread_id}/window"))->assertSessionHas('letters-close', true);
        $this->actingAs($admin)->getJson(Surface::Crm->url("/work/mail/messages/{$message->id}/state"))->assertOk()->assertJson(['state' => 'queued']);

        $message->forceFill(['send_state' => 'sent', 'sent_at' => now()])->save();
        $this->actingAs($admin)->getJson(Surface::Crm->url("/work/mail/messages/{$message->id}/state"))->assertJson(['state' => 'sent']);

        // Не ушло — повторная отправка из того же редактора убирает неудачное, файлы outbox не трогает.
        $failed = Message::create(['account_id' => $account, 'direction' => 'out', 'from_email' => 'deal@xcar.ru', 'subject' => 'AUT-26-920056',
            'send_state' => 'failed', 'send_error' => '550 no such user', 'created_by' => $admin->id, 'date_at' => now()]);
        $other = User::create(['name' => 'Иван', 'phone' => '79000000002', 'roles' => [Role::Admin], 'approved_at' => now()]);
        $this->assertNull(app(DropFailed::class)($failed->id, $other));
        $this->assertNull(app(DropFailed::class)($message->id, $admin));
        app(DropFailed::class)($failed->id, $admin);
        $this->assertNull(Message::find($failed->id));
        $this->assertNotNull(Message::find($message->id));

        $this->assertSame('Адрес получателя не существует или закрыт, нужно проверить «Кому»', SendError::words('Expected response code 250 but got 550: Mailbox unavailable'));
    }

    /** Сервер ответил «позже» (mail.ru, 451, 23.12.2026) — письмо пробует само; отказ и обрыв посреди отправки не повторяются. */
    public function test_temporary_refusal_is_retried_and_others_are_not(): void
    {
        Queue::fake([SendMessage::class, SaveSentCopy::class]);
        Event::fake([MessageFailed::class, MessageSent::class]);
        // Моделью: пароли ящика хранятся зашифрованными, и чтение голого «x» падает раньше отправки.
        $account = Account::forceCreate(['slug' => 'storage', 'title' => 'storage', 'email' => 'storage@xcar.ru', 'scope' => 'offers',
            'imap_host' => 'x', 'imap_username' => 'x', 'imap_password' => 'x', 'smtp_host' => 'x', 'smtp_username' => 'x', 'smtp_password' => 'x'])->id;
        $letter = fn () => tap(Message::create(['account_id' => $account, 'direction' => 'out', 'from_email' => 'storage@xcar.ru', 'subject' => 'Отчёт', 'text_body' => 'Фото', 'send_state' => 'queued', 'date_at' => now()]), fn (Message $m) => $m->addresses()->create(['kind' => 'to', 'email' => 'a@b.ru', 'position' => 0]));
        $smtp = new class implements TransportInterface {
            public ?Throwable $error = null;

            public function getSymfonyTransport(): static
            {
                return $this;
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                return $this->error ? throw $this->error : null;
            }

            public function __toString(): string
            {
                return 'stub://';
            }
        };
        Mail::shouldReceive('build')->andReturn($smtp);
        $try = function (Message $m, ?Throwable $e, int $retry = 0) use ($smtp): string {
            $smtp->error = $e;
            app()->call([new SendMessage($m->id, $retry), 'handle']);

            return $m->fresh()->send_state->value;
        };
        $later = new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 Temporary local problem - please try later".', 451);

        $first = $letter();
        $this->assertSame('queued', $try($first, $later));
        Queue::assertPushed(SendMessage::class, fn ($job) => $job->messageId === $first->id && $job->retry === 1 && $job->delay === 60);
        Event::assertNotDispatched(MessageFailed::class);
        $this->assertSame('sent', $try($first, null, 1));
        Queue::assertPushed(SaveSentCopy::class, 1);
        Event::assertDispatched(MessageSent::class, 1);

        // Попытки кончились; отказ навсегда; обрыв посреди отправки — «не ушло» сразу.
        $this->assertSame('failed', $try($last = $letter(), $later, count(SendMessage::RETRY_AFTER)));
        $this->assertSame('Почтовый сервер временно не принимает письма, можно повторить', SendError::words($last->fresh()->send_error));
        $this->assertSame('failed', $try($letter(), new UnexpectedResponseException('Expected response code "250" but got code "550", with message "550 no such user".', 550)));
        $this->assertSame('failed', $try($letter(), new TransportException('Connection to "smtp.mail.ru:465" timed out.')));
        Queue::assertPushed(SendMessage::class, 1);
        Event::assertDispatched(MessageFailed::class, 3);
    }
}
