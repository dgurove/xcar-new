<?php

namespace App\Offers;

use App\Park\City;
use App\Park\Vehicle;
use App\Park\VehicleState;
use Illuminate\Support\Carbon;

/**
 * Срок продажи по умолчанию — одна дверь (06.12.2026, владелец по Belgee X50 Альфы): публикация, возврат в продажу, «Возобновить»,
 * этап «Приём» без своего срока и отказ менеджера.
 * — Машина на нашей стоянке у вендора с `sale_park_open` (Альфа) — без срока (`null`): продаётся, пока не придёт заявка на выдачу
 *   (Альфа нашла покупателя сама, `Park\Actions\WithdrawSold` уводит продажу в архив).
 * — Иначе через `vendors.sale_days` дней (Альфа — неделя; пусто — общие `xcar.bids_window_days`) в 17:00, не позже срока
 *   обязывающего (`Binding::clampClose`).
 * Срок, вписанный рукой («Показ»), сюда не попадает: его не трогают вызывающие.
 */
final class SaleTerm
{
    /** Срок после отказа менеджера у вендора без «не актуально» (владелец: «на максимальный срок»; неделя, если своего нет). */
    public const REFUSAL_DAYS = 7;

    public static function closeAt(Offer $offer, Carbon $from, ?int $days = null): ?Carbon
    {
        if (self::untilRelease($offer)) {
            return null;
        }

        return Binding::clampClose($offer, Slots::closeFor($from, $days ?? $offer->vendor?->sale_days));
    }

    /**
     * Без срока: машина у нас на стоянке (ждём или стоит, как `Offer::onPark`), вендор продаёт такие до заявки на выдачу. Без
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
