<?php

namespace App\Billing;

use App\Support\FastAttributes;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Свой текст документа месяца, пока он черновик (`Closing::draft`, в базе его нет): номер и дата акта, основание, строка
 * (17.11.2026, `Invoice::actNo`, `registryLine`). Ключ — месяц и группа черновика; отправка (`FixClosingDocument`) переносит
 * их в записанный счёт и стирает строку.
 *
 * **Номер и дата акта и счёта — 1-е число следующего месяца** (10.12.2026, владелец: «отчет-акт за ноябрь и счет за ноябрь оба
 * 1 декабря, это логично; пусть даже и позже отправили — все равно 1 число»): «ОТЧЕТ-АКТ № 20261201-01 от 01.12.2026», счёт —
 * тем же номером и датой. Номер за день у продавца («-01», «-02» — по страховым) закрепляется за документом первой сверкой
 * (`reserve`), чтобы файл на сверке и счёт потом совпали; не сверяли — закрепляет запись документа (`FixClosingDocument`).
 */
class ClosingText extends Model
{
    use FastAttributes;

    public const FIELDS = ['act_no', 'act_at', 'basis', 'line_title'];

    protected $table = 'billing_closing_texts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['month' => 'date', 'act_at' => 'date'];
    }

    /** Номер дня парковки «ГГГГММДД-NN» — им же выходит счёт (свой номер акта другого вида счёт не трогает). */
    public const DAY_NO = '/^\d{8}-\d{2}$/';

    public static function for(\DateTimeInterface $month, string $group): ?self
    {
        return self::whereDate('month', $month->format('Y-m-01'))->where('group', $group)->first();
    }

    /** Номер счёта из закреплённого номера акта: только номер дня («20261201-01»), вписанный руками другой — нет. */
    public function code(): ?string
    {
        return preg_match(self::DAY_NO, (string) $this->act_no) ? $this->act_no : null;
    }

    /** День номера и даты документа месяца — 1-е число следующего месяца; месяц не кончился — сегодня (не из будущего). */
    public static function day(CarbonInterface $month): Carbon
    {
        return Carbon::parse($month->format('Y-m-01'))->addMonthNoOverflow()->startOfMonth()->min(now()->startOfDay());
    }

    /**
     * Закрепить номер и дату акта за документом месяца (письмо на сверку, запись документа): уже есть — тот же. Номер — следующий
     * за 1-е число у продавца, мимо выставленных и закреплённых (`Numbering::code`).
     */
    public static function reserve(CarbonInterface $month, string $group, Seller $seller): self
    {
        return DB::transaction(function () use ($month, $group, $seller) {
            $day = self::day($month);
            $text = self::whereDate('month', $month->format('Y-m-01'))->where('group', $group)->lockForUpdate()->first()
                ?? new self(['month' => $month->format('Y-m-01'), 'group' => $group]);
            if (filled($text->act_no)) {
                return $text;
            }
            $text->fill(['act_no' => Numbering::code($seller, $day), 'act_at' => $text->act_at ?? $day->toDateString()])->save();

            return $text;
        });
    }
}
