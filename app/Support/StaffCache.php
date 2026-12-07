<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Общие дорогие расчёты сотрудников — одна дверь (17.11.2026, «почему сервер так долго отдаёт»): раскладка «в какой вкладке
 * машина» (`OfferTabs`, `DealTabs`), числа колеса вкладок (`OfferController::counts`) и счётчики навигации (`Nav`).
 * Прежде у каждого был свой `Cache::remember` на 30 с и общий сброс `Nav::forgetStaffCounts` на любое событие сотрудникам
 * или парковке: кэш в Postgres читался по 15 раз за страницу, жил секунды, а после сброса каждый открытый клиент пересчитывал
 * одно и то же сам — десятки выборок по всем предложениям параллельно на двух ядрах.
 *
 * - Чтение — раз на запрос (значение лежит в атрибутах запроса; в консоли и очереди — без памяти).
 * - Сброс — не удалением ключей, а меткой времени группы (`bump`): значение свежее, если посчитано после метки и моложе
 *   срока. Две группы: `TABS` — раскладка вкладок и числа колеса, `COUNTS` — счётчики навигации. Событие про чат, почту,
 *   оплату или парковку бьёт только `COUNTS` (`Publisher`), событие про предложения и прямой `forgetStaffCounts` — обе.
 * - Пересчёт — один на всех (замок): кто пришёл вторым, ждёт результат первого, а не считает то же рядом. Не дождался за
 *   `WAIT` секунд — считает сам, без замка: медленный сосед не роняет страницу.
 * - Значение хранится сутки — **устаревшее отдаётся, пока считается новое** (29.11.2026: прод пять раз упал по памяти; каждое
 *   событие про предложения сбрасывало всё, ждавшие 4 с считали то же сами — раскладка сделок по 3000 запросов, числа
 *   модератора по 2–20 с, десятки параллельно). Считает один (замок), остальные берут прежнее и не ждут. `background` —
 *   и первый не ждёт: числа (колесо, таб-бар) пересчитываются после ответа (`defer`), и на весь сервер таких фоновых
 *   пересчётов один за раз. Своё действие только что сбросило (`bump` в запросе со своей сессией) — следующий запрос
 *   человека считает сразу: после «Оценить» он видит своё.
 */
final class StaffCache
{
    public const TABS = 'tabs';

    public const COUNTS = 'counts';

    /** Каталог сайта: личные числа разделов менеджера и покупателя (`Nav`), сброс — событие каталога (`Publisher`). */
    public const SITE = 'site';

    private const WAIT = 4;

    /** Сколько хранится посчитанное: устаревшее нужно, чтобы было что отдать, пока считается новое. */
    private const KEEP = 86400;

    /** Метка сессии: человек сам только что что-то поменял — следующему его запросу считать свежее, а не отдавать прежнее. */
    private const OWN = 'staff-cache-own';

    /**
     * @template T
     *
     * @param  Closure(): T  $compute
     * @param  ?string  $group  метка сброса; null — только срок
     * @param  bool  $background  есть прежнее — отдать его, а пересчитать после ответа
     * @param  ?float  $since  версия данных, по которым считают (`TabIndex::version`): посчитанное по другой — устаревшее, как
     *                         после сброса группы; в ключе она оставляла бы новый ключ пустым — и каждый раз считать до ответа
     * @return T
     */
    public static function remember(string $key, int $seconds, Closure $compute, ?string $group = self::TABS, bool $background = false, ?float $since = null): mixed
    {
        return self::perRequest('staff-cache:'.$key, function () use ($key, $seconds, $compute, $group, $background, $since) {
            $hit = Cache::get('staff-cache:'.$key);
            if (self::isFresh($hit, $seconds, $group, $since)) {
                return $hit['v'];
            }
            $stale = is_array($hit) && array_key_exists('v', $hit) ? $hit : null;
            $own = self::own();
            if ($stale && $background && ! $own && ! app()->runningInConsole()) {
                defer(fn () => self::refresh($key, $seconds, $compute, $group, $since), 'staff-cache:'.$key);

                return $stale['v'];
            }
            $lock = Cache::lock('staff-cache-lock:'.$key, 60);
            if (! $lock->get()) {
                // Считает сосед — прежнее сейчас, а не ждать его и не считать то же рядом.
                if ($stale && ! $own) {
                    return $stale['v'];
                }
                try {
                    $lock->block(self::WAIT);
                } catch (LockTimeoutException) {
                    return self::store($key, $seconds, $compute, $since);
                }
                // Пока ждали, сосед посчитал — берём его.
                self::forgetStamp($group);
                if (($hit = self::fresh($key, $seconds, $group, $since)) !== null) {
                    $lock->release();

                    return $hit['v'];
                }
            }
            try {
                return self::store($key, $seconds, $compute, $since);
            } finally {
                $lock->release();
            }
        });
    }

    /** Пересчёт после ответа: один на ключ и один на сервер; занято — останется прежнее до следующего запроса. */
    private static function refresh(string $key, int $seconds, Closure $compute, ?string $group, ?float $since = null): void
    {
        $lock = Cache::lock('staff-cache-lock:'.$key, 60);
        if (! $lock->get()) {
            return;
        }
        $busy = Cache::lock('staff-cache-busy', 120);
        if (! $busy->get()) {
            $lock->release();

            return;
        }
        try {
            self::forgetStamp($group);
            if (! self::isFresh(Cache::get('staff-cache:'.$key), $seconds, $group, $since)) {
                self::store($key, $seconds, $compute, $since);
            }
        } catch (\Throwable $e) {
            report($e);
        } finally {
            $busy->release();
            $lock->release();
        }
    }

    /** Человек сам только что поменял (метка `bump` в его сессии) — ему свежее. */
    private static function own(): bool
    {
        return ! app()->runningInConsole() && request()->hasSession() && (bool) request()->session()->get(self::OWN);
    }

    /** Расчёты группы устарели: посчитанное до этого момента больше не отдаётся. */
    public static function bump(string $group): void
    {
        Cache::forever('staff-cache-stamp:'.$group, microtime(true));
        self::forgetStamp($group);
        if (! app()->runningInConsole() && request()->hasSession() && ! request()->isMethodSafe()) {
            request()->session()->flash(self::OWN, true);
        }
        // Что уже прочитано в этом запросе, посчитано до правки — читается заново.
        if (! app()->runningInConsole()) {
            foreach (request()->attributes->keys() as $name) {
                if (str_starts_with($name, 'staff-cache:')) {
                    request()->attributes->remove($name);
                }
            }
        }
    }

    /** Забыть одно значение (личное, без группы): следующий запрос посчитает заново. */
    public static function forget(string $key): void
    {
        Cache::forget('staff-cache:'.$key);
        if (! app()->runningInConsole()) {
            request()->attributes->remove('staff-cache:'.$key);
        }
    }

    /** @return ?array{v: mixed, at: float} значение, посчитанное после сброса группы и моложе срока */
    private static function fresh(string $key, int $seconds, ?string $group, ?float $since = null): ?array
    {
        $hit = Cache::get('staff-cache:'.$key);

        return self::isFresh($hit, $seconds, $group, $since) ? $hit : null;
    }

    /** @phpstan-assert-if-true array{v: mixed, at: float} $hit */
    private static function isFresh(mixed $hit, int $seconds, ?string $group, ?float $since = null): bool
    {
        if (! is_array($hit) || ! array_key_exists('v', $hit) || microtime(true) - $hit['at'] > $seconds || ($hit['s'] ?? null) !== $since) {
            return false;
        }

        return $group === null || $hit['at'] > self::stamp($group);
    }

    private static function store(string $key, int $seconds, Closure $compute, ?float $since = null): mixed
    {
        // Время — начала расчёта: правка, случившаяся, пока считали, делает значение устаревшим. Версия — та, что была до расчёта.
        $at = microtime(true);
        $value = $compute();
        Cache::put('staff-cache:'.$key, ['v' => $value, 'at' => $at, ...($since !== null ? ['s' => $since] : [])], max($seconds * 2, self::KEEP));

        return $value;
    }

    private static function stamp(string $group): float
    {
        return (float) self::perRequest('staff-cache-stamp:'.$group, fn () => Cache::get('staff-cache-stamp:'.$group, 0));
    }

    private static function forgetStamp(?string $group): void
    {
        if ($group !== null && ! app()->runningInConsole()) {
            request()->attributes->remove('staff-cache-stamp:'.$group);
        }
    }

    /** Значение — раз на веб-запрос (атрибуты запроса); в консоли и очереди — каждый раз: там объект живёт весь процесс. */
    public static function perRequest(string $key, Closure $compute): mixed
    {
        $memo = app()->runningInConsole() ? null : request()->attributes;
        if ($memo?->has($key)) {
            return $memo->get($key);
        }
        $value = $compute();
        $memo?->set($key, $value);

        return $value;
    }
}
