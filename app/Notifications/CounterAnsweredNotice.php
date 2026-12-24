<?php

namespace App\Notifications;

use App\Offers\Bid;
use App\Offers\BidState;
use App\Support\Money;
use App\Support\Surface;
use App\Users\User;

/** Админам: менеджер ответил на контрпредложение — согласился (ждёт «Принять», резерв — уже в сделке) или отказался. */
final class CounterAnsweredNotice extends Notice
{
    public function __construct(private Bid $bid, private bool $agreed, private ?string $stuck = null) {}

    public function label(): string
    {
        return 'Ответ на контрпредложение';
    }

    public function title(): string
    {
        return ($this->agreed ? 'Согласие на ' : 'Отказ от ').Money::plain($this->bid->counter_amount);
    }

    public function text(): ?string
    {
        // Резерв согласился при идущей сделке, а передать сразу не вышло (19.11.2026) — передать руками «Отдать…».
        $how = match (true) {
            ! $this->agreed => 'Подтверждение снято',
            $this->stuck !== null => 'Передать вручную, '.$this->stuck,
            $this->bid->state === BidState::Accepted => 'Сделка открыта',
            default => 'Нужно принять и написать поставщику',
        };

        return $this->bid->user->name."\n".$this->bid->offer->titleWithYear()."\n".$how;
    }

    public function href(): string
    {
        return Surface::Crm->url("/offers/{$this->bid->offer->number}");
    }

    public function offerNumber(): ?int
    {
        return $this->bid->offer->number;
    }

    public function category(): string
    {
        return 'bids';
    }

    public function important(): bool
    {
        return $this->agreed;
    }

    public function actor(): ?User
    {
        return $this->bid->user;
    }
}
