<?php

namespace App\Search\Actions;

use App\Search\Recent;
use App\Users\User;

/** Стереть из истории поиска (18.12.2026): одну запись (смахнули строку) или весь вид на этом хосте («Очистить»). */
final class ForgetSearch
{
    public static function one(User $user, Recent $recent): void
    {
        if ($recent->user_id === $user->id) {
            $recent->delete();
        }
    }

    public static function all(User $user, ?string $kind = null): void
    {
        Recent::query()->mine($user)->when($kind, fn ($q) => $q->where('kind', $kind))->delete();
    }
}
