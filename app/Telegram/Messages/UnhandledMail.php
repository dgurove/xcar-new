<?php

namespace App\Telegram\Messages;

use App\Support\Surface;

/** Письма без ТС, которые никто не разобрал (30.12.2026, `Mail\Unhandled`) — Telegram-видом уведомления владельцу. */
final class UnhandledMail extends Message
{
    /** @param list<string> $lines */
    public function __construct(private string $title, private array $lines) {}

    public function ownerOnly(): bool
    {
        return true;
    }

    protected function title(): string
    {
        return $this->title;
    }

    protected function lines(): array
    {
        return $this->lines;
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return ['text' => 'Разобрать', 'url' => Surface::Crm->url('/letters')];
    }
}
