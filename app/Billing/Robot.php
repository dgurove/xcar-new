<?php

namespace App\Billing;

use App\Users\Role;
use App\Users\User;

/**
 * От чьего имени записывается то, что сделал не человек: оплата по ссылке, поступление из выписки, письмо и документ поставщика.
 * С 21.12.2026 — свой пользователь «XCAR» (`users.system`; владелец: «в истории пишется моё имя, якобы я это вручную сделал»),
 * до того — первый админ, владелец. Права — как у админа (`User::roleSet`), в «Истории» — «Автоматически».
 */
final class Robot
{
    private static ?int $id = null;

    public static function user(): User
    {
        if (self::$id && ($user = User::find(self::$id))) {
            return $user;
        }
        $user = User::where('system', true)->orderBy('id')->first() ?? self::legacy();
        self::$id = $user->id;

        return $user;
    }

    /** Кто был роботом до 21.12.2026 — первый админ: его старые записи (ссылки оплаты) тоже автоматические. */
    public static function legacy(): User
    {
        return User::withRole(Role::Admin)->orderBy('id')->firstOrFail();
    }

    /** @return list<int> пользователи, чьи записи — работа робота: системный и, для старых записей, прежний */
    public static function ids(): array
    {
        return array_values(array_unique([self::user()->id, self::legacy()->id]));
    }
}
