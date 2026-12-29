<?php

namespace App\Support;

use Closure;

/**
 * Прочитанное на показ — раз на запрос (17.11.2026, окно сделки: журнал пути, блоки маршрута и этапы читались по три-пять раз
 * разными кусками вида). Только GET в вебе: в действиях маршрут меняется посреди запроса, в очереди и консоли процесс живёт
 * долго — там каждый раз заново.
 */
final class ShowMemo
{
    /** Запоминает ли сейчас: только GET в вебе. */
    public static function on(): bool
    {
        return ! app()->runningInConsole() && request()->isMethodSafe();
    }

    /** Уже прочитано в этом запросе? Тогда берут готовое, а не свою выборку того же. */
    public static function has(string $key): bool
    {
        return self::on() && request()->attributes->has('show:'.$key);
    }

    public static function get(string $key, Closure $compute): mixed
    {
        if (! self::on()) {
            return $compute();
        }

        return StaffCache::perRequest('show:'.$key, $compute);
    }
}
