<?php

namespace App\Telegram\Messages;

use App\Offers\Deal;
use App\Support\Surface;
use App\Telegram\Text;
use App\Users\User;

/**
 * Покупатель по сделке — админам (01.12.2026, владелец: «не „Новый покупатель“ в заголовке, а нормально: вот такая-то сделка, для неё
 * указан такой-то покупатель, менеджер такой-то»; и не раньше, чем у покупателя есть имя — `Notify::dealBuyer`). Машина в заголовке,
 * ниже покупатель и кто ведёт сделку; кнопка — сделка в CRM.
 */
final class DealBuyer extends Message
{
    public function __construct(private Deal $deal, private User $buyer, private bool $changed = false) {}

    public function offer(): ?\App\Offers\Offer
    {
        return $this->deal->offer;
    }

    protected function title(): string
    {
        return ($this->changed ? 'Сменился покупатель: ' : 'Покупатель по сделке: ').$this->deal->offer->titleWithYear();
    }

    protected function lines(): array
    {
        // ИП — словом перед именем, если его нет в названии; организация и так с «ООО».
        $label = $this->buyer->buyerLabel();
        $label = $this->buyer->party?->kind === \App\Billing\PartyKind::Entrepreneur && ! preg_match('/^ИП\b/u', $label) ? 'ИП '.$label : $label;
        $who = match (true) {
            (bool) $this->deal->buyer => 'Менеджер '.$this->deal->buyer->name,
            (bool) $this->deal->holderWord() => $this->deal->holderWord(),
            $this->deal->ownSale() => 'Под себя',
            default => null,
        };

        // Менеджер оформляет на себя — одной строкой; время Telegram и так пишет, вместо него — какая это машина (номер убытка, 22.12.2026).
        $same = $this->deal->buyer && ($this->deal->buyer->is($this->buyer) || $this->deal->buyer->name === $this->buyer->name);

        return [$same ? 'Менеджер '.$this->deal->buyer->name.' оформляет на себя' : 'Покупатель '.$label, $same ? null : $who, Text::tag($this->deal->offer)];
    }

    protected function decisions(): array
    {
        return [];
    }

    protected function link(): array
    {
        return ['text' => 'Сделка в CRM', 'url' => Surface::Crm->url('/offers/'.$this->deal->offer->number)];
    }
}
