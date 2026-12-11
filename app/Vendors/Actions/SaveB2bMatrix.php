<?php

namespace App\Vendors\Actions;

use App\Offers\Pricing;
use App\Vendors\B2bTerm;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Наценки варианта B2B по диапазонам оценки (01.12.2026, начальник: «или 150к или 8 %, что меньше»). С 04.12.2026 у каждого
 * варианта свои диапазоны (начальник: «добавил диапазон по одному сценарию — и он во всех, не нравится»; у «Отказных» диапазонов
 * нет вовсе — одна строка «Любая оценка»): ступени варианта — его `floor_rules`, границы и «+ Диапазон» правят только его. В строке
 * — надбавка рублями, процентами или обоими с «что меньше / больше» (`[до, ₽, %, min|max]`), минусом — скидка к оценочной.
 */
final class SaveB2bMatrix
{
    /** Границы диапазонов варианта. @return list<int> */
    public static function bounds(B2bTerm $term): array
    {
        return array_values(array_map(fn ($r) => (int) $r[0], array_slice($term->rules(), 0, -1)));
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
            'range' => ['required', 'integer', 'min:0'],
            'kind' => ['required', 'in:rub,pct,both'],
            'sign' => ['nullable', 'in:plus,minus'],
            'rub' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pick' => ['nullable', 'in:min,max'],
        ];
    }

    /**
     * Окно диапазона: его границы и надбавка одной правкой (04.12.2026, начальник: «чтобы тут сам диапазон настраивался, а не только
     * значения»). «От» — граница предыдущего («до» соседа), «до» — своя; у первого «от» нет, у последнего «до». «Минус» — скидка
     * (рубли и проценты со знаком минус).
     */
    public function cell(B2bTerm $term, array $data): void
    {
        $this->edit($term, function (array $rows) use ($data) {
            $i = (int) $data['range'];
            abort_unless(isset($rows[$i]), 404);
            // Поле пришло — граница нужна (стёрли или 0 — ошибка под ним, а не тихо прежняя); не растут — ошибка под тем, что сломало порядок.
            $last = count($rows) - 1;
            foreach (['from' => $i - 1, 'to' => $i] as $field => $at) {
                if (! array_key_exists($field, $data) || $at < 0 || $at >= $last) {
                    continue;
                }
                if (! $data[$field]) {
                    throw ValidationException::withMessages([$field => 'Нужна граница']);
                }
                $rows[$at][0] = (int) $data[$field];
            }
            $grows = fn (int $at) => $at <= 0 || $at >= $last || (int) $rows[$at - 1][0] < (int) $rows[$at][0];
            if ($i > 0 && ! $grows($i - 1)) {
                throw ValidationException::withMessages(['from' => 'Больше «от» предыдущего диапазона: '.\App\Support\Money::nums((int) $rows[$i - 2][0])]);
            }
            if ($i < $last && ! $grows($i)) {
                throw ValidationException::withMessages(['to' => 'Больше «от»: '.\App\Support\Money::nums((int) $rows[$i - 1][0])]);
            }
            if ($i < $last - 1 && ! $grows($i + 1)) {
                throw ValidationException::withMessages(['to' => 'Меньше «до» следующего диапазона: '.\App\Support\Money::nums((int) $rows[$i + 1][0])]);
            }
            $sign = ($data['sign'] ?? 'plus') === 'minus' ? -1 : 1;
            $rub = (int) ($data['rub'] ?? 0);
            $pct = round((float) str_replace(',', '.', (string) ($data['pct'] ?? 0)), 2);
            if ($sign < 0 && $pct > 99) {
                throw ValidationException::withMessages(['pct' => 'Скидка не больше 99 %']);
            }
            if ($data['kind'] === 'both' && (! $rub || ! $pct)) {
                throw ValidationException::withMessages(['rub' => 'Нужны и рубли, и проценты']);
            }
            $rows[$i] = match ($data['kind']) {
                'rub' => [$rows[$i][0], $sign * $rub, 0],
                'pct' => [$rows[$i][0], 0, $sign * $pct],
                default => [$rows[$i][0], $sign * $rub, $sign * $pct, $data['pick'] ?? 'min'],
            };

            return $rows;
        });
    }

    /** «+ Диапазон»: делит последний — новая граница дальше последней (первая — миллион), надбавка как у последнего. */
    public function add(B2bTerm $term): void
    {
        $this->edit($term, function (array $rows) {
            $bounds = array_map(fn ($r) => (int) $r[0], array_slice($rows, 0, -1));
            $next = $bounds ? end($bounds) * 2 : 1_000_000;
            $last = end($rows);
            array_splice($rows, count($rows) - 1, 0, [[$next, ...array_slice($last, 1)]]);

            return $rows;
        });
    }

    /** «Убрать диапазон»: сливается со следующим (последний — с предыдущим). */
    public function remove(B2bTerm $term, int $i): void
    {
        $this->edit($term, function (array $rows) use ($i) {
            abort_unless(isset($rows[$i]) && count($rows) > 1, 404);
            array_splice($rows, $i, 1);
            $rows[array_key_last($rows)][0] = null;

            return $rows;
        });
    }

    /** Правка ступеней варианта под замком; не сходятся (границы не растут) — ошибка, ничего не пишется. */
    private function edit(B2bTerm $term, \Closure $change): void
    {
        DB::transaction(function () use ($term, $change) {
            $term = B2bTerm::whereKey($term->id)->lockForUpdate()->firstOrFail();
            $clean = Pricing::clean($change($term->rules()));
            if ($clean === null) {
                throw ValidationException::withMessages(['to' => 'Границы должны расти: каждая больше предыдущей']);
            }
            $term->update(['floor_rules' => $clean]);
        });
    }
}
