<?php

namespace App\Mail\Jobs;

use App\Mail\Message;
use App\Mail\Sender;
use App\Mail\SendState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Копия ушедшего письма в «Отправленные» ящика: mail.ru сам её не кладёт. Своей задачей (23.12.2026): в `SendMessage` копия на
 * 15 МБ зависала до её срока, и вместе с ней терялось «ушло» — отчёт парковки 17 минут стоял «отправляется». Адресату отсюда
 * ничего не уходит. Копия уже в ящике (её узнала синхронизация по Message-ID) — второй нет.
 */
final class SaveSentCopy implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 3;

    /** @var list<int> между попытками синхронизация успевает узнать копию, что легла, а ответа не дала */
    public array $backoff = [300, 900];

    public function __construct(public int $messageId)
    {
        $this->onConnection('database-long')->onQueue('mail');
    }

    public function handle(Sender $sender): void
    {
        $message = Message::with(['account', 'addresses', 'attachments', 'thread'])->find($this->messageId);
        if ($message?->send_state === SendState::Sent && $message->imap_uid === null && $message->appended_to_sent_at === null) {
            $sender->saveCopy($message);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Почта: копия в «Отправленные» не сохранилась', ['message' => $this->messageId, 'error' => $e?->getMessage()]);
    }
}
