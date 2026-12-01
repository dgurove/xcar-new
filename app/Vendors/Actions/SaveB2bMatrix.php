<?php

namespace App\Vendors\Actions;

use App\Offers\Pricing;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Матрица наценок B2B (01.12.2026, начальник: «как в этом диапазоне параллельную надбавку +100к проставить и написать условия…
 * или 150к или 8 %, что меньше», «матрицу формировать»; владелец выбрал макет v2): строки — диапазоны оценки, столбцы — варианты
 * (`B2bTerm`), в клетке — надбавка рублями, процентами или обоими с «что меньше / больше» (`[до, ₽, %, min|max]`). Ступени
 * варианта — его столбец в `floor_rules`; границы у всех вариантов вендора одни и те же, меняются только здесь и сразу у всех.
 */
final class SaveB2bMatrix
{
    /** Границы диапазонов вендора: по первому варианту. @return list<int> */
    public static function bounds(Vendor $vendor): array
    {
        $first = B2bTerm::of($vendor)->first();

        return $first ? array_values(array_map(fn ($r) => (int) $r[0], array_slice($first->rules(), 0, -1))) : [];
    }

    /** Подпись диапазона: «до 500 000 ₽», «500 000 – 2 млн ₽», «от 2 млн ₽», один — «Любая оценка». */
    public static function rangeLabel(array $bounds, int $i): string
    {
        $n = fn (int $v) => $v >= 1_000_000 && $v % 100_000 === 0 ? str_replace('.', ',', (string) ($v / 1_000_000)).' млн' : \App\Support\Money::nums($v);

        return match (true) {
            $bounds === [] => 'Любая оценка',
            $i === 0 => 'до '.$n($bounds[0]).' ₽',
            $i === count($bounds) => 'от '.$n($bounds[$i - 1]).' ₽',
            default => $n($bounds[$i - 1]).' – '.$n($bounds[$i]).' ₽',
        };
    }

    public static function cellRules(): array
    {
        return [
            'term' => ['required', 'integer'],
            'range' => ['required', 'integer', 'min:0'],
            'kind' => ['required', 'in:rub,pct,both'],
            'rub' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pick' => ['nullable', 'in:min,max'],
        ];
    }

    /** Клетка: надбавка варианта в диапазоне. */
    public function cell(Vendor $vendor, array $data): void
    {
        $this->edit($vendor, function (Collection $terms) use ($data) {
            $term = $terms->firstWhere('id', (int) $data['term']) ?? abort(404);
            $rows = $term->rules();
            $i = (int) $data['range'];
            abort_unless(isset($rows[$i]), 404);
            $rub = (int) ($data['rub'] ?? 0);
            $pct = round((float) str_replace(',', '.', (string) ($data['pct'] ?? 0)), 2);
            $row = match ($data['kind']) {
                'rub' => [$rows[$i][0], $rub, 0],
                'pct' => [$rows[$i][0], 0, $pct],
                default => [$rows[$i][0], $rub, $pct, $data['pick'] ?? 'min'],
            };
            if ($data['kind'] === 'both' && (! $rub || ! $pct)) {
                throw ValidationException::withMessages(['rub' => 'Впишите и рубли, и проценты']);
            }
            $rows[$i] = $row;
            $term->floor_rules = $rows;
        });
    }

    /** Граница диапазона `i` (его «до»): у всех вариантов сразу. */
    public function bound(Vendor $vendor, int $i, int $below): void
    {
        $this->edit($vendor, function (Collection $terms) use ($i, $below) {
            foreach ($terms as $term) {
                $rows = $term->rules();
                abort_unless(isset($rows[$i]) && $i < count($rows) - 1, 404);
                $rows[$i][0] = $below;
                $term->floor_rules = $rows;
            }
        });
    }

    /** «+ Диапазон»: делит последний — новая граница дальше последней, надбавки как у последнего. */
    public function add(Vendor $vendor): void
    {
        $this->edit($vendor, function (Collection $terms) {
            $bounds = self::bounds($terms->first()->vendor);
            $next = $bounds ? end($bounds) * 2 : 1_000_000;
            foreach ($terms as $term) {
                $rows = $term->rules();
                $last = end($rows);
                array_splice($rows, count($rows) - 1, 0, [[$next, ...array_slice($last, 1)]]);
                $term->floor_rules = $rows;
            }
        });
    }

    /** «Убрать диапазон»: сливается со следующим (последний — с предыдущим). */
    public function remove(Vendor $vendor, int $i): void
    {
        $this->edit($vendor, function (Collection $terms) use ($i) {
            foreach ($terms as $term) {
                $rows = $term->rules();
                abort_unless(isset($rows[$i]) && count($rows) > 1, 404);
                array_splice($rows, $i, 1);
                $rows[array_key_last($rows)][0] = null;
                $term->floor_rules = $rows;
            }
        });
    }

    /**
     * Границы всех вариантов — как у первого (варианты, заведённые до матрицы, бывают со своими): у каждого диапазона первого —
     * надбавка этого варианта при нижней границе диапазона.
     */
    private static function align(Collection $terms): void
    {
        $bounds = array_map(fn ($r) => $r[0], array_slice($terms->first()->rules(), 0, -1));
        foreach ($terms->slice(1) as $term) {
            $rows = $term->rules();
            if (array_map(fn ($r) => $r[0], array_slice($rows, 0, -1)) === $bounds) {
                continue;
            }
            $step = function (int $v) use ($rows) {
                foreach ($rows as $r) {
                    if ($r[0] === null || $v < $r[0]) {
                        return $r;
                    }
                }

                return end($rows);
            };
            $term->floor_rules = array_map(fn ($below, $i) => [$below, ...array_slice($step($i ? $bounds[$i - 1] : 0), 1)], [...$bounds, null], array_keys([...$bounds, null]));
        }
    }

    /** Правка всех вариантов вендора под замком; ступени, что не сходятся (границы не растут), — ошибка, ничего не пишется. */
    private function edit(Vendor $vendor, \Closure $change): void
    {
        DB::transaction(function () use ($vendor, $change) {
            $terms = B2bTerm::where('vendor_id', $vendor->id)->ordered()->lockForUpdate()->get()->each->setRelation('vendor', $vendor);
            abort_if($terms->isEmpty(), 404);
            self::align($terms);
            $change($terms);
            foreach ($terms as $term) {
                $clean = Pricing::clean($term->floor_rules);
                if ($clean === null) {
                    throw ValidationException::withMessages(['below' => 'Границы должны расти: каждая больше предыдущей']);
                }
                $term->floor_rules = $clean;
                $term->save();
            }
        });
    }
}
