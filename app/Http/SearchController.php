<?php

namespace App\Http;

use App\Search\Search;
use App\Search\Term;
use App\Support\Surface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Поиск в шапке — один на три хоста (`Search\Search::for` по поверхности). Во фрейм выпадающего списка — кусок
 * `search/results`; открыли адрес руками или обновили — та же выдача страницей.
 */
final class SearchController
{
    public function __invoke(Request $request)
    {
        $q = trim((string) $request->query('q'));
        // Без JIT (18.12.2026, замер на проде: «газель» у модератора — 515 мс, из них 408 — компиляция JIT, сам запрос около 110):
        // выборка предложений с кругом модератора и подзапросами слов база оценивает выше `jit_above_cost`, а выдача — десяток
        // строк, компиляция ей не окупается никогда. `set local` — только на эту транзакцию (так же `OfferController::counts`).
        // Нашлось другим проходом (без лишних слов, в другой раскладке, `Search::run`) — подсветка и строка «Результаты для …» по нему.
        [$groups, $term] = DB::transaction(function () use ($request, $q) {
            DB::statement('set local jit = off');

            return Search::run($request->user(), Term::of($q), Surface::current());
        });

        return view($request->header('Turbo-Frame') ? 'search.frame' : 'search.page', ['q' => $q, 'groups' => $groups, 'term' => $term]);
    }
}
