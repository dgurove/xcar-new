<?php

namespace App\Users;

/**
 * Что открыто модератору сверх основы — черновиков предложений: админ отмечает в ссылке и в карточке человека.
 * Хранится в `users.access` рядом с галками парковки (`Park\Area`), поэтому значения с префиксом: почта CRM и почта
 * парковки — разные стороны. «Оплаты», закупки, настройки и люди — только админу, галок для них нет. Продажа (29.12.2026, владелец:
 * Алине и Лизе) — `User::canSell`, что можно с конкретным ТС — `Offers\Selling`.
 */
enum CrmArea: string
{
    case Mail = 'crm.mail';
    case Sale = 'crm.sale';

    public function label(): string
    {
        return match ($this) {
            self::Mail => 'Почта: «Из писем» и переписка',
            self::Sale => 'Цена продажи, публикация и «Отдать»',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $a) => $a->value, self::cases());
    }
}
