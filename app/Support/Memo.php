<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Once;

/**
 * Память «раз на веб-запрос» и в очереди, пока идёт пачка. Списки на всех (`ExtraAsk::frozen`, `RepriceAsk::dealDue`,
 * `ReplyReview::waiting`…) в вебе берутся одним запросом через `once`, а в консоли и очереди — каждый раз заново: там `once`
 * жил бы весь процесс. Раскладка вкладок (`TabIndex::rebuild`) считается в очереди и спрашивала их по каждой сделке —
 * 3000 запросов на пересчёт. `batch` включает память на время пачки и стирает её в конце.
 *
 * На месте: `Memo::fresh() ? $load() : once($load)` — `once` должен стоять у вызывающего, ключ у него — место вызова.
 */
final class Memo
{
    private static int $depth = 0;

    /** Считать заново (консоль и очередь вне пачки), а не брать из памяти. */
    public static function fresh(): bool
    {
        return app()->runningInConsole() && self::$depth === 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function batch(Closure $run): mixed
    {
        if (! app()->runningInConsole()) {
            return $run();
        }
        self::$depth++;
        try {
            return $run();
        } finally {
            if (--self::$depth === 0) {
                Once::flush();
            }
        }
    }
}
