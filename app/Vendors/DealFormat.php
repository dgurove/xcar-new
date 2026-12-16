<?php

namespace App\Vendors;

use App\Cars\HasLabels;

/**
 * Формат сделки с вендором (решение владельца): прямая — напрямую собственнику
 * или лизингу без страховой; комиссионная — оплата через нас как комиссионера;
 * поставщику — покупатель платит страховой. С 05.10.2026 — схема сделки по умолчанию (`DealScheme::forVendor`):
 * прямая — «страхователю по ДКП», остальные — «ПРАЙМ по счёту»; «страховой напрямую» выбирает админ.
 * Выкуп (09.10.2026, Каркаде; до 16.12.2026 «Оптом», владелец: слова «оптовая» у нас нет) — выкупаем мы, менеджер платит нам по счёту ПРАЙМ; схему при принятии не выбирают.
 */
enum DealFormat: string
{
    use HasLabels;

    case Direct = 'direct';
    case Commission = 'commission';
    case Supplier = 'supplier';
    case Wholesale = 'wholesale';

    public function label(): string
    {
        return match ($this) {
            self::Direct => 'Прямая, страхователю по ДКП',
            self::Commission => 'Комиссионная, ПРАЙМ по счёту',
            self::Supplier => 'Поставщику',
            self::Wholesale => 'Выкуп, ПРАЙМ по счёту',
        };
    }
}
