<?php

namespace App\Notifications;

use App\Offers\PriceTalk;
use App\Support\Money;

/** Админам: менеджер ответил на новую цену сделки (28.12.2026, `PriceTalk`) — назвал свою или согласен на нашу; ход наш. */
final class PriceTalkAnsweredNotice extends Notice
{
    public function __construct(private PriceTalk $talk, private string $state) {}

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return PriceTalk::whereKey($this->talk->id)->value('state') === $this->state && parent::shouldSend($notifiable, $channel);
    }

    public function label(): string
    {
        return 'Ответ по цене сделки';
    }

    public function title(): string
    {
        return ($this->state === PriceTalk::AGREED ? 'Согласие на ' : 'Предлагает ').Money::rub($this->talk->price);
    }

    public function text(): ?string
    {
        // Имя — строкой, как у прочих уведомлений о менеджере; ТС — капсулой по номеру.
        return $this->talk->user?->shortName() ?? 'Менеджер';
    }

    public function href(): string
    {
        return \App\Support\Surface::Crm->url('/offers/'.$this->talk->offer->number);
    }

    public function offerNumber(): ?int
    {
        return $this->talk->offer->number;
    }

    public function category(): string
    {
        return 'managers';
    }

    public function important(): bool
    {
        return true;
    }
}
