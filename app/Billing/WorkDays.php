<?php

namespace App\Billing;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** «В течение трёх рабочих дней» — без выходных; праздники в сроках не учитываются, для выбора дня подписания — `holiday`. */
final class WorkDays
{
    /** Праздники из года в год (ст. 112 ТК): «месяц-день». */
    private const HOLIDAYS = ['01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08', '02-23', '03-08', '05-01', '05-09', '06-12', '11-04'];

    /** Переносы по постановлениям Правительства (на 2027 год — № 1187 от 17.09.2026): дописывать каждый год. */
    private const MOVED = ['2026-12-31', '2027-02-22', '2027-05-03', '2027-05-10', '2027-06-14', '2027-11-05', '2027-12-31'];

    /** Праздник или перенесённый выходной (28.12.2026: менеджеру предлагали подписание 1, 4 и 5 января). */
    public static function holiday(CarbonInterface $day): bool
    {
        return in_array($day->format('m-d'), self::HOLIDAYS, true) || in_array($day->format('Y-m-d'), self::MOVED, true);
    }

    public static function add(CarbonInterface $from, int $days): Carbon
    {
        $at = Carbon::instance($from);
        while ($days > 0) {
            $at->addDay();
            if ($at->isWeekday()) {
                $days--;
            }
        }

        return $at;
    }

    /** Назад на столько рабочих дней — для пересчёта срока, что считали `add` (`Workflow\Stage::subLimit`). */
    public static function sub(CarbonInterface $from, int $days): Carbon
    {
        $at = Carbon::instance($from);
        while ($days > 0) {
            $at->subDay();
            if ($at->isWeekday()) {
                $days--;
            }
        }

        return $at;
    }
}
