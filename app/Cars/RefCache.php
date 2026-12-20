<?php

namespace App\Cars;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Марки и модели по id — в памяти процесса (20.12.2026, журналы прода: каждое чтение предложения тянуло машину, а машина —
 * марку и модель отдельными запросами (`Car::$with`); в «Принять подтверждение» это 18 запросов, на странице машины — десяток).
 * Справочники маленькие (500 марок, 5 000 моделей): строка живёт 5 минут, правка справочника снимает её сразу
 * (`Brand`/`CarModel::booted`), откат транзакции — всё (свежезаведённое могло не остаться). Отдаёт копии: машина может
 * повесить на свою марку связь, соседняя её не увидит.
 */
final class RefCache
{
    private const TTL = 300;

    /** @var array<class-string, array<int, array{0: Model, 1: int}>> */
    private static array $rows = [];

    /**
     * @param  class-string<Model>  $class
     * @param  list<int|string>  $ids
     */
    public static function many(string $class, array $ids): Collection
    {
        $now = time();
        $want = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $miss = array_values(array_filter($want, fn (int $id) => ! isset(self::$rows[$class][$id]) || self::$rows[$class][$id][1] < $now));
        if ($miss) {
            $found = $class::query()->whereIn((new $class)->getKeyName(), $miss)->get();
            foreach ($found as $m) {
                self::$rows[$class][(int) $m->getKey()] = [$m, $now + self::TTL];
            }
            // Нет в базе — не помним: появится, найдётся следующим запросом.
            foreach (array_diff($miss, $found->modelKeys()) as $gone) {
                unset(self::$rows[$class][$gone]);
            }
        }

        return (new $class)->newCollection(array_values(array_filter(array_map(
            fn (int $id) => isset(self::$rows[$class][$id]) ? clone self::$rows[$class][$id][0] : null, $want))));
    }

    /** @param  class-string<Model>  $class */
    public static function one(string $class, int|string|null $id): ?Model
    {
        return $id ? self::many($class, [$id])->first() : null;
    }

    /** @param  class-string<Model>  $class */
    public static function forget(string $class, int|string|null $id = null): void
    {
        if ($id === null) {
            unset(self::$rows[$class]);
        } else {
            unset(self::$rows[$class][(int) $id]);
        }
    }

    public static function flush(): void
    {
        self::$rows = [];
    }
}
