<?php

namespace App\Http\Admin;

use App\Offers\CarView;
use App\Offers\Deal;
use App\Offers\DeferredSheets;
use App\Offers\Offer;
use Illuminate\Http\Request;

/**
 * Отложенные шторки страницы и окна машины (20.12.2026, `DeferredSheets`): клиент шлёт рецепты всех пустых шторок
 * (`q` — JSON `{id: [кусок, аргументы]}`), ответ — эти шторки целиком, тем же `CarView`, что у окна.
 */
final class CarSheetsController
{
    public function __invoke(Request $request, Offer $offer)
    {
        $want = json_decode((string) $request->query('q'), true);
        $deal = $request->query('deal') ? Deal::find((int) $request->query('deal')) : null;
        $view = CarView::for($offer, $request->user(), deal: $deal?->offer_id === $offer->id ? $deal : null);
        $items = is_array($want) ? DeferredSheets::resolve($view, array_slice($want, 0, 40, true)) : [];

        return response()->view('admin.car.deferred-sheets', $view->vars() + ['items' => $items])->header('Cache-Control', 'no-store');
    }
}
