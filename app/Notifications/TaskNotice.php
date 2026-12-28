<?php

namespace App\Notifications;

use App\Support\Surface;
use App\Users\User;

/**
 * Задача — человеку лично (13.12.2026, владелец: «пуш и Telegram — передали лично, срок вышел (один раз), срочное; остальное тихо —
 * строкой и числом»). Ссылка — сама задача: в CRM список с открытым окном машины, в XCAR Tasks — там же (`?task=`, `WebPushChannel`).
 * Одна строка ленты на задачу (`collapses`). Выполненное поручение автору — тихой строкой (`DONE`).
 */
final class TaskNotice extends Notice
{
    public const URGENT = 'urgent';

    public const PASSED = 'passed';

    public const ASSIGNED = 'assigned';

    public const OVERDUE = 'overdue';

    /** Каждое утро, пока не сделано (`Tasks\Actions\TickTasks::remind`). */
    public const WAITING = 'waiting';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public function __construct(
        public readonly int $taskId,
        private string $why,
        private string $what,
        private ?string $carLine = null,
        private ?User $by = null,
        private ?string $note = null,
        private bool $toManager = false,
    ) {}

    public function label(): string
    {
        return 'Задачи';
    }

    public function title(): string
    {
        // Событие заголовком, без имени (кто — аватаром строки, `actor`): глагол прошедшего времени у имени требует рода.
        return match ($this->why) {
            self::PASSED => 'Вам передали задачу',
            self::ASSIGNED => 'Вам поставили задачу',
            self::OVERDUE => 'Срок задачи вышел',
            self::WAITING => 'Задача ещё не сделана',
            self::DONE => 'Задача выполнена',
            self::CANCELLED => 'Задача отменена',
            default => 'Срочная задача',
        };
    }

    public function text(): ?string
    {
        return implode("\n", array_filter([$this->what, $this->carLine, $this->by && $this->why !== self::OVERDUE ? $this->by->name : null, $this->note]));
    }

    public function href(): string
    {
        return ($this->toManager ? Surface::Tasks : Surface::Crm)->url('/?task='.$this->taskId);
    }

    public function subject(): string
    {
        return '/?task='.$this->taskId;
    }

    public function collapses(?User $user): bool
    {
        return true;
    }

    public function category(): string
    {
        return 'tasks';
    }

    public function icon(): string
    {
        return 'done-circle';
    }

    public function actor(): ?User
    {
        return $this->by;
    }

    public function car(): ?string
    {
        return null;
    }

    /** Не по вкладкам (`Responsibility`): задача уже его. */
    public function tabs(): ?array
    {
        return null;
    }

    public function quiet(): bool
    {
        return in_array($this->why, [self::DONE, self::CANCELLED], true);
    }

    public function important(): bool
    {
        return ! $this->quiet();
    }

    public function toTelegram(): ?array
    {
        return $this->quiet() ? null : ['title' => $this->title(), 'lines' => array_values(array_filter([$this->what, $this->carLine, $this->by?->name, $this->note])), 'button' => 'Открыть задачу'];
    }
}
