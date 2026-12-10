<?php

namespace App\Telegram\Messages;

use App\Support\Surface;
use App\Users\User;

/** По одноразовой ссылке админа пришёл новый менеджер или сотрудник: доступ у него уже есть, решать нечего. */
final class ManagerJoined extends Message
{
    public function __construct(private User $manager) {}

    protected function title(): string
    {
        return $this->manager->isParking() ? 'Новый управляющий парковкой' : 'Новый '.mb_strtolower($this->manager->rolesLabel());
    }

    protected function lines(): array
    {
        $creator = $this->manager->invite?->creator;

        return [
            $this->manager->name,
            $this->manager->phone ? $this->manager->phoneFormatted() : null,
            $this->manager->email,
            $creator ? 'По ссылке от '.$creator->name : null,
            self::moment($this->manager->created_at),
        ];
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return match (true) {
            $this->manager->isParking() => ['text' => 'Парковка в CRM', 'url' => Surface::Crm->url('/settings/users?preset=park')],
            $this->manager->isLogist() || $this->manager->isDriver() => ['text' => 'Логистика в CRM', 'url' => Surface::Crm->url('/settings/users?preset=logistics')],
            $this->manager->isSuperBuyer() => ['text' => 'Покупатели в CRM', 'url' => Surface::Crm->url('/settings/users?preset=buyers')],
            default => ['text' => 'Менеджеры в CRM', 'url' => Surface::Crm->url('/settings/users?preset=managers')],
        };
    }
}
