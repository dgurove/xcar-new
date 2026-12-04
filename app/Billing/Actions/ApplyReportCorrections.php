<?php

namespace App\Billing\Actions;

use App\Billing\Acts\ReportCorrections;
use App\Park\Actions\ReleasePast;
use App\Park\Actions\SetDates;
use App\Park\Actions\UpdateVehicle;
use App\Park\EventType;
use App\Support\Ago;
use App\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Внести отмеченные правки страховой (`ReportCorrections`) теми же дверями, что руками в карточке ТС: поля — `UpdateVehicle`,
 * даты — `SetDates`, выдать ТС «на стоянке» — `ReleasePast`. В ленту ТС — откуда правка: «по письму страховой 03.12».
 * Убрать без их дня выдачи нечем — такие строки решают в карточке ТС.
 */
final class ApplyReportCorrections
{
    public function __construct(private UpdateVehicle $update, private SetDates $dates, private ReleasePast $release) {}

    /** @param list<string> $ids отмеченные правки @return int сколько внесено */
    public function __invoke(ReportCorrections $fix, array $ids, User $by): int
    {
        $why = 'По письму страховой '.Ago::day($fix->message->date_at ?? now());
        $done = 0;
        DB::transaction(function () use ($fix, $ids, $by, $why, &$done) {
            foreach ($fix->items as $x) {
                if (! in_array($x['id'], $ids, true)) {
                    continue;
                }
                $v = $x['vehicle']->fresh();
                $day = fn (?string $d) => $d ? Carbon::createFromFormat('d.m.Y', $d)->startOfDay() : null;
                match ($x['kind']) {
                    'field' => ($this->update)($v, $x['field'] === 'brand' ? ['brand_id' => $x['brand_id'], 'model_id' => null] : [$x['field'] === 'policy' ? 'policy_no' : $x['field'] => $x['theirs']], $by),
                    'dates' => ($this->dates)($v, $by, $x['field'] === 'intake' ? $day($x['theirs']) : null, $x['field'] === 'release' ? $day($x['theirs']) : null),
                    'add' => $x['stored'] && ! $v->released_at
                        ? ($this->release)($v, $by, $day($x['theirs'])->setTime(12, 0), $why, [])
                        : ($this->dates)($v, $by, null, $day($x['theirs'])),
                    default => null,
                };
                if ($x['kind'] !== 'remove') {
                    $v->log(EventType::Note, $by, ['text' => $why.': '.mb_strtolower($x['label']).' '.$x['theirs']]);
                    $done++;
                }
            }
        });

        return $done;
    }
}
