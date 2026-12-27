<?php

namespace App\Telegram\Messages;

use App\Support\Surface;

/** Задачи, которым негде нажать (`tasks:audit --nightly`, 27.12.2026), — только владельцу. */
final class TasksAuditDigest extends Message
{
    /** @param  list<string>  $misses */
    public function __construct(private array $misses) {}

    public function ownerOnly(): bool
    {
        return true;
    }

    protected function title(): string
    {
        return 'Задачи без кнопки: '.count($this->misses);
    }

    protected function lines(): array
    {
        return [...array_slice($this->misses, 0, 15), ...(count($this->misses) > 15 ? ['и ещё '.(count($this->misses) - 15)] : [])];
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return ['text' => 'Открыть задачи', 'url' => Surface::Crm->url('/')];
    }
}
