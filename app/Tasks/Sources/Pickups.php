<?php

namespace App\Tasks\Sources;

use App\Http\Admin\PickupController;
use App\Logistics\Transport;
use App\Tasks\Draft;
use App\Tasks\Kind;
use Illuminate\Support\Facades\DB;

/**
 * Задачи вывоза (13.12.2026) — те же условия, что вкладки «Вывоза» (`PickupController::query`): назначить исполнителя (Катя),
 * документы СДЭКом и ответ поставщику про вывоз (Лиза). «Показать контакты» и письмо о дате вывоза — дело сделки (`Deals`).
 */
final class Pickups
{
    private const TABS = [
        'pickup_assign' => [Kind::PickupAssign, 'assign', 'Назначить исполнителя вывоза'],
        'pickup_docs' => [Kind::Cdek, 'docs', 'Отправить документы на вывоз СДЭКом'],
        'pickup_mail' => [Kind::PickupMail, 'mail', 'Ответить поставщику про вывоз'],
    ];

    /** @param ?list<int> $offerIds только эти машины @return list<Draft> */
    public static function drafts(?array $offerIds = null): array
    {
        $out = [];
        foreach (self::TABS as $tab => [$kind, $suffix, $title]) {
            $rows = PickupController::query($tab)
                ->when($offerIds !== null, fn ($q) => $q->whereIn('transports.car_id', DB::table('offers')->whereIn('id', $offerIds ?: [0])->select('car_id')))
                ->get(['transports.id', 'transports.car_id', 'transports.created_at', 'transports.assigned_at', 'transports.supplier_wrote_at']);
            $offers = self::offers($rows->pluck('car_id')->unique()->all());
            foreach ($rows as $t) {
                $offer = $offers[$t->car_id] ?? null;
                if (! $offer) {
                    continue;
                }
                $since = match ($suffix) {
                    'docs' => $t->assigned_at ?? $t->created_at,
                    'mail' => $t->supplier_wrote_at ?? $t->created_at,
                    default => $t->created_at,
                };
                $out[] = new Draft(key: 'pickup:'.$t->id.':'.$suffix, kind: $kind, title: $title, offerId: (int) $offer->id,
                    vendorId: $offer->vendor_id ? (int) $offer->vendor_id : null, since: $since);
            }
        }

        return $out;
    }

    /** Машина вывоза — её живое предложение (не архив и не отмена), последнее. @return array<int, object> */
    private static function offers(array $carIds): array
    {
        if (! $carIds) {
            return [];
        }

        return DB::table('offers')->whereIn('car_id', $carIds)->whereNotIn('state', ['archived', 'cancelled'])
            ->orderBy('id')->get(['id', 'car_id', 'vendor_id'])->keyBy('car_id')->all();
    }
}
