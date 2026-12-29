<?php

namespace App\Http\Middleware;

use App\Offers\Offer;
use App\Offers\Selling;
use Closure;
use Illuminate\Http\Request;

/**
 * Предложение CRM в руках человека: админу — любое, модератору — черновик не из закупки (`Offer::isEditableBy`).
 * Чужое — 404: не подсказывать, что оно есть. `offer.edit:sell` — ещё и продажа этого ТС в его руках (`Offers\Selling`).
 */
class EnsureOfferEditable
{
    public function handle(Request $request, Closure $next, ?string $right = null)
    {
        $offer = $request->route('offer');
        abort_unless($offer instanceof Offer && $offer->isEditableBy($request->user())
            && ($right !== 'sell' || Selling::opens($request->user(), $offer)), 404);

        return $next($request);
    }
}
