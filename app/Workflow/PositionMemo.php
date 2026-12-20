<?php

namespace App\Workflow;

use Illuminate\Support\Collection;

/**
 * Позиции маршрута предложения в действии (POST в вебе) — раз до первой записи (20.12.2026, журналы прода: «Принять
 * подтверждение» читало шаг со стадиями, блоками и выходами 8 раз, ~40 запросов из 185; «Отдать», «Отказ» — так же).
 * Сбрасывается любой записью позиции (`eloquent.saved/deleted`, AppServiceProvider), откатом транзакции и явным `forget`
 * там, где позиции правят запросом мимо модели. На показ (GET) — связь у самого предложения (`Offer::position`); в
 * консоли и очереди памяти нет: там один «запрос» на весь процесс.
 */
final class PositionMemo
{
    private const KEY = 'position-memo';

    public static function on(): bool
    {
        return ! app()->runningInConsole() && ! request()->isMethod('GET');
    }

    /** @param  callable(): Collection  $load */
    public static function get(int $offerId, callable $load): Collection
    {
        $memo = request()->attributes->get(self::KEY, []);
        if (! isset($memo[$offerId])) {
            $memo[$offerId] = $load();
            request()->attributes->set(self::KEY, $memo);
        }

        return $memo[$offerId];
    }

    public static function forget(?int $offerId): void
    {
        if (app()->runningInConsole() || ! $offerId) {
            return;
        }
        $memo = request()->attributes->get(self::KEY, []);
        unset($memo[$offerId]);
        request()->attributes->set(self::KEY, $memo);
    }

    public static function flush(): void
    {
        app()->runningInConsole() || request()->attributes->remove(self::KEY);
    }
}
