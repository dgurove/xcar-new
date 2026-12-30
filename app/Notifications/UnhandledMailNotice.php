<?php

namespace App\Notifications;

use App\Support\Plural;
use App\Support\Surface;
use App\Users\User;

/**
 * Письма без ТС, которые никто не разобрал (30.12.2026, `Mail\Unhandled`): только владельцу, со звуком, отключить нельзя, повторяется
 * каждый час, пока не разберут (`Mail\Actions\UnhandledAlarm`). В ленте и центре уведомлений одна строка: новое заменяет прежнее.
 */
final class UnhandledMailNotice extends Notice
{
    /** @param list<string> $lines строки писем: кто и тема */
    public function __construct(private int $count, private array $lines) {}

    public function label(): string
    {
        return 'Письма не разобраны';
    }

    public function title(): string
    {
        return $this->count === 1 ? 'Письмо не разобрано' : $this->count.' '.Plural::of($this->count, ['письмо не разобрано', 'письма не разобраны', 'писем не разобрано']);
    }

    public function text(): ?string
    {
        return implode("\n", $this->lines);
    }

    public function href(): string
    {
        return Surface::Crm->url('/letters');
    }

    public function category(): string
    {
        return 'supplier_mail';
    }

    public function collapses(?User $user): bool
    {
        return true;
    }

    public function urgent(): bool
    {
        return true;
    }

    public function critical(): bool
    {
        return true;
    }

    public function important(): bool
    {
        return true;
    }

    public function alarm(): bool
    {
        return true;
    }

    public function icon(): string
    {
        return 'mail';
    }
}
