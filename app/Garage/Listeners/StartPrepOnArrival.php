<?php

namespace App\Garage\Listeners;

use App\Logistics\Events\TransportMoved;
use App\Logistics\Point;

/**
 * Вывоз довёз гаражную машину («Привёз» в логистике) — к её менеджеру или, взятую под себя, к нам: начинается подготовка
 * (06.10.2026). Бумаги со страховой могут ещё идти — готовить можно, продавать нет (`MoveCar`). Выдачу гаражной с нашей
 * парковки ведёт `Park\Listeners\SyncOffer`.
 */
final class StartPrepOnArrival
{
    public function handle(TransportMoved $e): void
    {
        // На стоянку логиста — ещё не довезли (18.10.2026): подготовка — когда последний отрезок привезёт к менеджеру.
        if ($e->step !== 'delivered' || $e->transport->destination === Point::Depot || ! ($offer = $e->transport->saleOffer())) {
            return;
        }
        $offer->garageCar()->first()?->startPrep($e->by);
    }
}
