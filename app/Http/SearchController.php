<?php

namespace App\Http;

use App\Search\Recent;
use App\Search\Results;
use App\Search\Search;
use App\Search\Term;
use App\Support\Surface;
use Illuminate\Http\Request;

/**
 * Поиск — свой раздел `/search` на четырёх хостах (18.12.2026, владелец: «отдельным полноценным разделом», таб «Поиск» в
 * капсуле; `Search\Search::run` по поверхности, экран — `Search\Results`). Пустой запрос — история (`Search\Recent`): открытые
 * лентой, запросы строками. Во фрейм — только выдача или история (`search/frame`): тело экрана `search-body` и выпадающий
 * список шапки ПК `global-search`; открыли адрес, обновили, вернулись «Назад» — та же выдача страницей. JIT базы выключен
 * миграцией `database_jit_off`: свой `set local` больше не нужен.
 */
final class SearchController
{
    public function __invoke(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $group = $request->query('group');
        $user = $request->user();
        // Нашлось другим проходом (без лишних слов, в другой раскладке, `Search::run`) — подсветка и строка «Результаты для …» по нему.
        // Меньше двух знаков — только история: выдачу по одной букве экран не просит, а адрес `?q=a` гонял бы поиск впустую.
        [$groups, $term] = mb_strlen($q) >= 2 ? Search::run($user, Term::of($q), Surface::current()) : [[], Term::of('')];
        $results = new Results($groups, $term, $q, is_string($group) ? $group : null);
        $recents = mb_strlen($q) < 2 ? ['hits' => Recent::of($user, Recent::HIT), 'queries' => Recent::of($user, Recent::QUERY)] : null;
        $data = ['q' => $q, 'results' => $results, 'recents' => $recents];

        return $request->header('Turbo-Frame') ? response()->view('search.frame', $data)->header('Vary', 'Turbo-Frame') : view('search.page', $data);
    }
}
