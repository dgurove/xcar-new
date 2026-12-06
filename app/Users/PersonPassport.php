<?php

namespace App\Users;

use App\Billing\Actions\SaveBuyerData;
use App\Billing\Party;
use App\Billing\PartyKind;
use App\Billing\PartyRules;
use Illuminate\Http\Request;

/**
 * Паспорт сотрудника и исполнителя вывоза (06.12.2026, владелец: прислали паспорт водителя, а приложить некуда; «паспорт по желанию, но
 * если прикрепили — пусть распознаётся», «редактор исполнителя до ума везде»). Хранится как у покупателя — контрагентом человека
 * (`Party::forUser`): скан `StorePassportScan`, чтение `ReadPassport`, плитки и поля `x-billing.passport-*`. Кто правит: админ и
 * модератор — любого, логист — своего исполнителя. Шторка — `x-people.passport`, сохранение — `PUT /people/{user}/passport`.
 */
final class PersonPassport
{
    public static function of(User $person): bool
    {
        return $person->isDriver() || $person->isContractor();
    }

    public static function allows(User $me, User $person): bool
    {
        return self::of($person) && ($me->isAdmin() || $me->isModerator() || ($me->isLogist() && $person->logist_id === $me->id));
    }

    /** Скан или файл контрагента — паспорт того, кого `$me` правит. */
    public static function partyAllows(User $me, int $partyId): bool
    {
        return User::where('party_id', $partyId)->get()->contains(fn (User $u) => self::allows($me, $u));
    }

    /** Поля паспорта из формы шторки (`buyer[...]`, как у покупателя); ФИО — и имя человека (`SaveBuyerData::renameBuyer`). */
    public static function save(Request $request, User $person): void
    {
        PartyRules::squeeze($request);
        $data = $request->validate(PartyRules::passport('buyer'), PartyRules::messages(), ['buyer.name' => 'ФИО'])['buyer'];
        $party = Party::forUser($person);
        $party->fill(['kind' => PartyKind::Person] + array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $data))->save();
        SaveBuyerData::renameBuyer($party);
    }
}
