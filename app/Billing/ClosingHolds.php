<?php

namespace App\Billing;

use App\Park\Vehicle;
use App\Users\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ТС, убранная из документа месяца (17.12.2026, СОГАЗ Москва: «убрать временно из списка за ноябрь мерс CLA, за ноябрь без него
 * доки отправить, и акт, и счёт переделать»): документ месяца собирается без неё (`Closing::items`), её сутки остаются
 * невыставленными. Вернули — она снова в документе: живой просто растёт, отправленный показывает «Изменилось после отправки» и
 * уходит исправленным тем же номером. На странице документа — плашкой «Убрана из документа … Вернуть» (`closing-alerts`).
 */
final class ClosingHolds
{
    public const TABLE = 'park_closing_holds';

    /** @return list<int> ТС, убранные из документов этого месяца */
    public static function ids(CarbonInterface $month): array
    {
        return DB::table(self::TABLE)->where('month', $month->copy()->startOfMonth()->toDateString())->pluck('vehicle_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function put(Vehicle $vehicle, CarbonInterface $month, ?User $by): void
    {
        DB::table(self::TABLE)->updateOrInsert(['vehicle_id' => $vehicle->id, 'month' => $month->copy()->startOfMonth()->toDateString()],
            ['user_id' => $by?->id, 'created_at' => now(), 'updated_at' => now()]);
        self::changed();
    }

    public static function drop(Vehicle $vehicle, CarbonInterface $month): void
    {
        DB::table(self::TABLE)->where('vehicle_id', $vehicle->id)->where('month', $month->copy()->startOfMonth()->toDateString())->delete();
        self::changed();
    }

    /** Документы и их кэши считаются заново: сверка отправленного (`drift`), число «выставить», сводка «Счетов и актов». */
    private static function changed(): void
    {
        StorageDays::touch();
        Closing::forgetPending();
    }
}
