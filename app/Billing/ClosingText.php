<?php

namespace App\Billing;

use App\Support\FastAttributes;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Свой текст документа месяца, пока он черновик (`Closing::draft`, в базе его нет): основание и строка (17.11.2026, `registryLine`),
 * и номер, закреплённый за документом (`code`). Ключ — месяц и группа черновика; отправка (`FixClosingDocument`) переносит их в
 * записанный счёт и стирает строку.
 *
 * **Номер и дата счёта и акта — 1-е число следующего месяца** (10.12.2026, владелец: «отчет-акт за ноябрь и счет за ноябрь оба
 * 1 декабря, пусть даже и позже отправили»): «ОТЧЕТ-АКТ № 20261201-01 от 01.12.2026», счёт тем же номером и датой; номер акта —
 * всегда номер счёта (своих «Номер акта» и «Дата акта» больше нет: «чтобы не было, что счёт -03, а акт -01»). Номер — из единой
 * базы на месте страховой (`DocNumbers`, `doc_slots`); выдаёт его полночь 1-го (`billing:month-numbers`), а раньше неё —
 * первая сверка или запись документа (`reserve`).
 */
class ClosingText extends Model
{
    use FastAttributes;

    public const FIELDS = ['basis', 'line_title'];

    protected $table = 'billing_closing_texts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['month' => 'date', 'act_at' => 'date'];
    }

    public static function for(\DateTimeInterface $month, string $group): ?self
    {
        return self::whereDate('month', $month->format('Y-m-01'))->where('group', $group)->first();
    }

    /** День номера и даты документа месяца — 1-е число следующего месяца; месяц не кончился — сегодня (не из будущего). */
    public static function day(CarbonInterface $month): Carbon
    {
        return self::first($month)->min(now()->startOfDay());
    }

    /** Номер, который документ месяца получит сейчас: закреплённый, иначе его место на 1-е или следующий свободный. */
    public static function preview(CarbonInterface $month, string $group): string
    {
        // Группа без места получит его при закреплении последней (`reserve`) — тем же расчётом, чтобы показанное совпало с выданным.
        $slot = self::onFirst($month) && DocNumbers::slotted($group) ? (DocNumbers::slot($group) ?? DocNumbers::lastSlot() + 1) : null;

        return self::for($month, $group)?->code ?? DocNumbers::peek(self::day($month), $slot);
    }

    /**
     * Закрепить номер за документом месяца (полночь 1-го, письмо на сверку, запись документа): уже есть — тот же. Месяц кончился —
     * на 1-е число на месте группы (нет места — заводится последним), иначе — следующий за сегодня.
     */
    public static function reserve(CarbonInterface $month, string $group, Seller $seller, ?string $title = null): self
    {
        return DB::transaction(function () use ($month, $group, $seller, $title) {
            $text = self::whereDate('month', $month->format('Y-m-01'))->where('group', $group)->lockForUpdate()->first()
                ?? new self(['month' => $month->format('Y-m-01'), 'group' => $group]);
            if (filled($text->code)) {
                return $text;
            }
            $slot = self::onFirst($month) && DocNumbers::slotted($group) ? DocNumbers::slot($group, true, $title) : null;
            $text->fill(['code' => DocNumbers::take(self::day($month), 'month', ['seller' => $seller->value, 'closing' => $month->format('Y-m').'|'.$group], $slot)])->save();

            return $text;
        });
    }

    /** Месяц кончился — номер на 1-е число и место группы. */
    private static function onFirst(CarbonInterface $month): bool
    {
        return self::first($month)->lte(now()->startOfDay());
    }

    private static function first(CarbonInterface $month): Carbon
    {
        return Carbon::parse($month->format('Y-m-01'))->addMonthNoOverflow()->startOfMonth();
    }
}
