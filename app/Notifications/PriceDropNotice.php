<?php

namespace App\Notifications;

use App\Offers\Offer;
use App\Support\Ago;
use App\Support\Money;

/**
 * «Цена снижена» (30.11.2026, владелец) — менеджерам, кому открыта машина (`Offers\Actions\NotifyPriceDrop`). Как новое
 * предложение: строкой ленты всегда, пуш и Telegram — по теме «Новые предложения» (`OffersPack`); бот предложений о снижении
 * не пишет, поэтому основной бот пишет и его подписчикам.
 */
final class PriceDropNotice extends Notice
{
    use OffersPack;

    public function __construct(private Offer $offer, private int $from) {}

    public function label(): string
    {
        return 'Цена снижена';
    }

    public function title(): string
    {
        return 'Цена снижена: '.$this->offer->titleWithYear();
    }

    public function text(): ?string
    {
        $at = $this->offer->bids_close_at;

        return Money::plain($this->from, sign: false).' → '.Money::plain((int) $this->offer->asking_price)
            .($at ? ', приём до '.($at->isToday() ? $at->format('H:i') : Ago::day($at, true)) : '');
    }

    public function href(): string
    {
        return "/offers/{$this->offer->number}";
    }

    public function subject(): string
    {
        return "/offers/{$this->offer->number}";
    }

    public function offerNumber(): ?int
    {
        return $this->offer->number;
    }

    public function icon(): string
    {
        return 'trending-down';
    }

    protected function skipsOffersBot(): bool
    {
        return false;
    }

    public function telegramSubject(): ?string
    {
        return self::offerSubject($this->offer->id);
    }

    protected function visibleOffer(): ?Offer
    {
        return $this->offer;
    }
}
