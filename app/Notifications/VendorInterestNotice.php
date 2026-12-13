<?php

namespace App\Notifications;

use App\Mail\Message;
use App\Offers\Offer;
use App\Support\Surface;

/**
 * Поставщик ответил на наш интерес без сделки («ГОТС поступили на реализацию…», 13.12.2026, `Offers\VendorInterest`): машина в
 * «Есть подтверждения» группой «Поставщик ответил» — отдать менеджеру или выставить. Сотрудникам сделок.
 */
final class VendorInterestNotice extends Notice
{
    public function __construct(private Offer $offer, private Message $letter) {}

    public function label(): string
    {
        return 'Ответ на интерес';
    }

    public function title(): string
    {
        return ($this->offer->vendor?->name ?? 'Поставщик').' ответил на интерес';
    }

    public function text(): ?string
    {
        return \App\Offers\InsurerReplies::words($this->letter) ?: 'Отдать менеджеру или выставить в продажу';
    }

    public function href(): string
    {
        return Surface::Crm->url('/offers/'.$this->offer->number);
    }

    public function category(): string
    {
        return 'supplier_mail';
    }
}
