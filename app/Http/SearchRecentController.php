<?php

namespace App\Http;

use App\Live\Stream;
use App\Search\Actions\ForgetSearch;
use App\Search\Actions\RememberSearch;
use App\Search\Recent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * История поиска на сервере (18.12.2026, `Search\Recent`). Запомнить — запрос клиента по ходу работы (`fetch` с keepalive из
 * global_search_controller: выбрали строку, нажали «Найти»), ответ пустой, как у `Live\VisitedController`; прежние записи из
 * localStorage браузера приходят один раз пачкой (`items`). Стереть одну — смахнули строку (Turbo Stream убирает её на месте),
 * «Очистить» — вид целиком, экран поиска заново.
 */
final class SearchRecentController
{
    public function store(Request $request)
    {
        $user = $request->user();
        $items = $request->input('items');
        if (is_array($items)) {
            // Старые сверху вниз от новых: последний в списке — самый старый, его время раньше всех.
            DB::transaction(function () use ($user, $items) {
                foreach (array_slice(array_values($items), 0, 16) as $i => $item) {
                    $at = now()->subSeconds($i + 1);
                    is_string($item) ? RememberSearch::query($user, $item, $at) : (is_array($item) ? RememberSearch::hit($user, $item, $at) : null);
                }
            });

            return response()->noContent();
        }
        if (is_string($q = $request->input('q')) && $q !== '') {
            RememberSearch::query($user, $q);
        }
        if ($request->filled('href')) {
            RememberSearch::hit($user, $request->only(['title', 'sub', 'href', 'photo', 'icon']));
        }

        return response()->noContent();
    }

    public function destroy(Request $request, Recent $recent)
    {
        abort_unless($recent->user_id === $request->user()->id, 404);
        ForgetSearch::one($request->user(), $recent);
        if (str_contains((string) $request->header('Accept'), Stream::TYPE)) {
            return Stream::response('<turbo-stream action="remove" target="recent-'.$recent->id.'"></turbo-stream>');
        }

        return redirect('/search');
    }

    public function clear(Request $request)
    {
        $kind = $request->query('kind');
        ForgetSearch::all($request->user(), in_array($kind, [Recent::QUERY, Recent::HIT], true) ? $kind : null);

        return redirect('/search');
    }
}
