<?php

namespace App\Telegram\Messages;

use App\Support\Surface;
use App\Users\User;

/** У менеджера появился покупатель: просто знать, решать нечего. */
final class BuyerJoined extends Message
{
    public function __construct(private User $buyer) {}

    // Кто завёл — в заголовке, кого — строкой (01.12.2026, владелец: «не „Новый покупатель“ в заголовке, а нормально»).
    protected function title(): string
    {
        $manager = $this->buyer->manager;

        return $manager ? $manager->name.' завёл покупателя' : 'Новый покупатель без менеджера';
    }

    protected function lines(): array
    {
        return [
            $this->buyer->buyerLabel(),
            $this->buyer->phone ? $this->buyer->phoneFormatted() : null,
            $this->buyer->email,
            self::moment($this->buyer->created_at),
        ];
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return ['text' => 'Покупатели в CRM', 'url' => Surface::Crm->url('/settings/users?preset=buyers')];
    }
}
