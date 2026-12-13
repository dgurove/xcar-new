<?php

namespace App\Tasks;

use App\Billing\WorkDays;
use App\Workflow\Stage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Срок задачи по норме вида (`Kind::norm`, правится в «Кто что делает»). Часы считаются в рабочем окне 9–20 по Москве: пришло
 * вечером или ночью — с 9 утра (2 часа вечером — до 11:00, владелец 13.12.2026).
 */
final class Due
{
    private const TZ = 'Europe/Moscow';

    private const OPEN = 9;

    private const CLOSE = 20;

    /** $step — срок шага маршрута (для нормы `step` и когда у дела свой срок). */
    public static function of(?string $norm, ?CarbonInterface $since, ?CarbonInterface $step = null): ?Carbon
    {
        $since = $since ? Carbon::instance($since) : now();

        return match ($norm) {
            'letter' => Stage::letterDeadline($since),
            'h2' => self::hours($since, 2),
            'h4' => self::hours($since, 4),
            'd1' => WorkDays::add($since, 1),
            'm30' => $since->copy()->addMinutes(30),
            'step' => $step ? Carbon::instance($step) : null,
            default => null,
        };
    }

    private static function hours(Carbon $since, int $hours): Carbon
    {
        $at = $since->copy()->setTimezone(self::TZ);
        if ($at->hour < self::OPEN) {
            $at->setTime(self::OPEN, 0);
        }
        $due = $at->copy()->addHours($hours);
        if ($due->hour >= self::CLOSE && ! ($due->hour === self::CLOSE && $due->minute === 0) || ! $due->isSameDay($at)) {
            $due = $at->copy()->addDay()->setTime(self::OPEN, 0)->addHours($hours);
        }

        return $due->setTimezone(config('app.timezone'));
    }

    /** Поручение по умолчанию: сегодня к 19:00, после 17:00 — завтра к 12:00 (владелец). */
    public static function manual(): Carbon
    {
        $now = now()->setTimezone(self::TZ);

        return ($now->hour < 17 ? $now->copy()->setTime(19, 0) : $now->copy()->addDay()->setTime(12, 0))->setTimezone(config('app.timezone'));
    }
}
