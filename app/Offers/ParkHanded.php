<?php

namespace App\Offers;

use App\Support\Memo;
use App\Support\OneCar;
use App\Support\ShowMemo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ТС сделки выдали с нашей парковки покупателю (28.12.2026, владелец по Polo 0328/046/01192/26: «выдача только после подписания
 * происходит»: ТС выдали 24.12, а сделка четыре дня стояла на «Записи на подписание»). Одна дверь на два вывода:
 * — поставщик оплату подтвердил (`prepaid_at`) — договор у него подписан: шаги подписания проходятся (`MarkContractSigned::byRelease`,
 *   зовут `SyncOffer::released` и вход в шаг, `Listeners\SignedOnRelease`);
 * — оплаты нет вовсе — ТС, похоже, купил кто-то другой, а сделка висит: дело «Проверить, кто купил ТС» (`Position::todo`), сделку сама
 *   система не закрывает. 28.12.2026 таких четыре.
 * Выдача поставщику или страхователю и выдача до начала сделки — не она. Прежние выдачи без «кому» — покупателю.
 */
final class ParkHanded
{
    /** Над сделкой `d`: когда выдали покупателю; null — не выдавали. */
    private const AT_SQL = "(select max(pv.released_at) from park_vehicles pv join offers o on o.car_id = pv.car_id
            where o.id = d.offer_id and pv.state = 'released' and pv.released_at >= d.created_at
            and not exists (select 1 from park_vehicle_events pe where pe.vehicle_id = pv.id and pe.type = 'released' and pe.created_at >= d.created_at
                and pe.payload->>'to' in ('Вендору', 'Страхователю')))";

    /**
     * Над сделкой `d`: выдали, а поставщику никто не платил. Только у вендора, где платят до получения (Альфа, `pay_before_pickup`):
     * у Совкомбанка ТС забирают раньше оплаты.
     */
    private const UNPAID_SQL = 'd.closed_at is null and not d.parallel and d.prepaid_at is null and d.paid_in_at is null and d.supplier_paid_at is null
            and exists (select 1 from offers vo join vendors v on v.id = vo.vendor_id where vo.id = d.offer_id and v.pay_before_pickup)
            and '.self::AT_SQL.' is not null';

    /** Над `offer_positions`: позиция продажи, где нужно проверить, кто купил (`Position::NEEDS_US_SQL`). */
    public const DUE_SQL = 'exists (select 1 from deals d where d.offer_id = offer_positions.offer_id and '.self::UNPAID_SQL.')';

    /** Когда ТС этой сделки выдали покупателю, свежим запросом. */
    public static function at(Deal $deal): ?Carbon
    {
        $row = DB::selectOne('select '.self::AT_SQL.' as at from deals d where d.id = ?', [$deal->id]);

        return $row?->at ? Carbon::parse($row->at) : null;
    }

    /** offer_id → когда выдали: выдана, а не оплачена. Одним запросом на список. @return Collection<int, Carbon> */
    public static function unpaid(): Collection
    {
        return Memo::fresh() ? self::rows() : once(fn () => self::rows());
    }

    /** Когда выдали эту машину, если она не оплачена: на её странице — запросом по ней, в списке — из общего. */
    public static function unpaidAt(int $offerId): ?Carbon
    {
        return (OneCar::is($offerId) ? ShowMemo::get('park-handed:'.$offerId, fn () => self::rows($offerId)) : self::unpaid())->get($offerId);
    }

    /** @return Collection<int, Carbon> */
    private static function rows(?int $offerId = null): Collection
    {
        return collect(DB::select('select d.offer_id, '.self::AT_SQL.' as at from deals d where '.self::UNPAID_SQL.($offerId ? ' and d.offer_id = '.$offerId : '')))
            ->mapWithKeys(fn ($r) => [(int) $r->offer_id => Carbon::parse($r->at)]);
    }
}
