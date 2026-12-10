<?php

namespace App\Notifications;

use App\Offers\Interest;
use App\Users\User;

/** Менеджеру: его покупатель проявил интерес. Ведёт на страницу оффера на сайте. */
final class BuyerInterestNotice extends Notice
{
    public function __construct(private Interest $interest) {}

    public function label(): string
    {
        return 'Интерес покупателя';
    }

    public function title(): string
    {
        return $this->interest->user->name.': интерес к '.$this->interest->offer->titleWithYear();
    }

    public function text(): ?string
    {
        return $this->interest->comment ?: 'Нужно связаться с покупателем';
    }

    public function href(): string
    {
        return "/offers/{$this->interest->offer->number}";
    }

    public function offerNumber(): ?int
    {
        return $this->interest->offer->number;
    }

    public function actor(): ?User
    {
        return $this->interest->user;
    }

    public function category(): string
    {
        return 'interest';
    }

    /** Интерес — в теме «Покупатели» (`Categories::topics`). */
    public function topic(): string
    {
        return 'people';
    }
}
