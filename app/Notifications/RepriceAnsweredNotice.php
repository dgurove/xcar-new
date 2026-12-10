<?php

namespace App\Notifications;

use App\Offers\RepriceAsk;
use App\Support\Money;

/**
 * Админам: менеджер ответил про новую закупочную (28.10.2026). С 10.11.2026 ответ — его цена: по сделке «предлагает N» —
 * решать нам (важное), по подтверждению — его новая цена, отказ — сделка отменена или подтверждение снято.
 */
final class RepriceAnsweredNotice extends Notice
{
    public function __construct(private RepriceAsk $ask) {}

    public function label(): string
    {
        return 'Ответ про закупочную';
    }

    public function title(): string
    {
        $ask = $this->ask;

        // Имя — строкой ниже, машина — капсулой (11.12.2026, владелец: «двоеточие — это нейрослоп»).
        return match ($ask->state) {
            RepriceAsk::OFFERED => 'Предлагает '.Money::plain((int) $ask->offered_price),
            RepriceAsk::AGREED => $ask->agreesOnly() ? 'Согласие на закупочную '.Money::plain($ask->to_price)
                : ($ask->counter_price ? 'Согласие на ' : 'Новая цена ').Money::plain((int) ($ask->bid_id ? $ask->bid?->amount : $ask->deal?->amount)),
            default => 'Отказ от закупочной '.Money::plain($ask->to_price),
        };
    }

    public function text(): ?string
    {
        $who = $this->ask->user?->shortName() ?? 'Менеджер';

        return match ($this->ask->state) {
            RepriceAsk::OFFERED => $who.($this->ask->counter_price ? ', от контрпредложения отказ' : '').', принять, контрпредложение или отказ',
            RepriceAsk::AGREED => $who,
            default => $who.($this->ask->deal_id ? ', сделка отменена, ТС в продаже' : ', подтверждение снято'),
        };
    }

    public function href(): string
    {
        return \App\Support\Surface::Crm->url('/offers/'.$this->ask->offer->number);
    }

    public function offerNumber(): ?int
    {
        return $this->ask->offer->number;
    }

    public function category(): string
    {
        return 'managers';
    }

    public function important(): bool
    {
        return in_array($this->ask->state, [RepriceAsk::DECLINED, RepriceAsk::OFFERED], true);
    }
}
