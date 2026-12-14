<?php

namespace App\Billing;

use App\Cars\HasLabels;

/** Кто контрагент: юрлицо, ИП, самозанятый или человек — от вида зависят реквизиты в счёте и что нужно для выплаты. */
enum PartyKind: string
{
    use HasLabels;

    case Company = 'company';
    case Entrepreneur = 'ip';
    case SelfEmployed = 'npd';
    case Person = 'person';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Юр. лицо',
            self::Entrepreneur => 'ИП',
            self::SelfEmployed => 'Самозанятый',
            self::Person => 'Физ. лицо',
        };
    }

    /** Значок вида (смысл `Support\Icon`): человек, ИП, организация — одним местом для шторок покупателя и собственника. */
    public function icon(): string
    {
        return match ($this) {
            self::Company => 'company',
            self::Entrepreneur, self::SelfEmployed => 'sole-trader',
            self::Person => 'person',
        };
    }
}
