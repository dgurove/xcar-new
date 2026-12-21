<?php

namespace App\Offers;

use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use Illuminate\Support\Carbon;

/**
 * Срок продажи по умолчанию — одна дверь (06.12.2026, владелец по Belgee X50 Альфы).
 * — «Выставить в продажу» (`ScheduleOffer`, «сейчас» и слотом) — `publishAt`: 3 дня с выхода (`xcar.bids_window_days`) в 17:00,
 *   как обещает строка «Показ» черновика (21.12.2026, владелец: «раз он публикует на 3 дня — пусть публикуется на 3 дня»; Андрей
 *   выставил пачкой 5 машин Альфы, они ушли «без срока»).
 * — Возврат в продажу, «Возобновить», этап «Приём» без своего срока и отказ менеджера — `closeAt`: машина на нашей стоянке у вендора
 *   с `sale_park_open` (Альфа) — 2 недели (`PARK_DAYS`; до 21.12.2026 — без срока, «до заявки на выдачу»; владелец: «не „без
 *   срока“, а 2 недели»); иначе через `vendors.sale_days` дней (Альфа — неделя; пусто — общие `xcar.bids_window_days`) в 17:00.
 * Всё — не позже срока обязывающего (`Binding::clampClose`). Срок, вписанный рукой («Показ»), сюда не попадает: его не трогают
 * вызывающие.
 */
final class SaleTerm
{
    /** Срок после отказа менеджера у вендора без «не актуально» (владелец: «на максимальный срок»; неделя, если своего нет). */
    public const REFUSAL_DAYS = 7;

    /** Машина Альфы на нашей стоянке — в продаже две недели (21.12.2026, владелец). */
    public const PARK_DAYS = 14;

    public static function closeAt(Offer $offer, Carbon $from, ?int $days = null): Carbon
    {
        if (self::untilRelease($offer)) {
            $days = max(self::PARK_DAYS, (int) $days);
        }

        return Binding::clampClose($offer, Slots::closeFor($from, $days ?? $offer->vendor?->sale_days));
    }

    /** Срок выставления — 3 дня с выхода в 17:00, без срока поставщика и правила стоянки (21.12.2026, владелец). */
    public static function publishAt(Offer $offer, Carbon $from): Carbon
    {
        return Binding::clampClose($offer, Slots::closeFor($from));
    }

    /**
     * Две недели: машина у нас на стоянке (ждём или стоит, как `Offer::onPark`) у вендора с `sale_park_open`. Без
     * городского фильтра парковки: срок ставят и часы, и админ из другого города.
     */
    public static function untilRelease(Offer $offer): bool
    {
        return (bool) $offer->vendor?->sale_park_open && $offer->car_id
            && Vehicle::withoutGlobalScope(City::SCOPE)->where('car_id', $offer->car_id)->whereIn('state', [VehicleState::Expected, VehicleState::Stored])->exists();
    }

    /** После отказа менеджера — сутки и «не актуально» (`LapseRefused`), а не обычный срок без письма. */
    public static function refusalLapses(Offer $offer): bool
    {
        return (bool) $offer->vendor?->refusal_not_actual;
    }
}
