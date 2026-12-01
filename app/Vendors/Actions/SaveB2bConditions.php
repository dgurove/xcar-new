<?php

namespace App\Vendors\Actions;

use App\Support\Plural;
use App\Vendors\B2bCondition;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Условия вариантов B2B строками матрицы (01.12.2026, владелец: «как удобнее сделать ввод всяких дополнительных приколюх
 * текстовых»; макет v2): встроенные строки — колонки варианта (`final_price`, `no_auction` — галочки; `binding_days`, `pay_days`,
 * `pickup_days` — дни), свои — `B2bCondition` (галочка или со значением), отметки — `B2bTerm::extras`. Клетка — «Нет | Есть» и
 * значение; своё условие — завести с отметками у вариантов, переименовать, удалить (у вариантов пропадает).
 */
final class SaveB2bConditions
{
    /** Встроенные строки: ключ колонки варианта => [название, вид]. */
    public const BUILTIN = [
        'final_price' => ['Без переоценок', 'check'],
        'no_auction' => ['Без торгов', 'check'],
        'binding_days' => ['Срок обязывающего', 'days'],
        'pay_days' => ['Оплата', 'workdays'],
        'pickup_days' => ['Вывоз', 'days'],
    ];

    /** Значение клетки словами: «✓», «10 дней», «за 3 раб. дня», «30 дней»; не отмечено — null. */
    public static function cell(B2bTerm $term, string $key): ?string
    {
        $days = fn (int $n, bool $work = false) => $n.' '.($work ? 'раб. ' : '').Plural::of($n, ['день', 'дня', 'дней']);
        if (isset(self::BUILTIN[$key])) {
            $v = $term->{$key};

            return match (self::BUILTIN[$key][1]) {
                'check' => $v ? '✓' : null,
                'workdays' => $v ? 'за '.$days((int) $v, true) : null,
                default => $v ? ($key === 'pickup_days' ? 'за ' : '').$days((int) $v) : null,
            };
        }
        $mark = ((array) $term->extras)[substr($key, 1)] ?? null;

        return $mark === true ? '✓' : (is_string($mark) && $mark !== '' ? $mark : null);
    }

    /** Клетка: `key` — встроенный ключ или «c{id}» своего условия; `on` — есть ли у варианта; `value` — дни или текст. */
    public function set(Vendor $vendor, B2bTerm $term, string $key, bool $on, ?string $value): void
    {
        abort_unless($term->vendor_id === $vendor->id, 404);
        $value = trim((string) $value);
        if (isset(self::BUILTIN[$key])) {
            if (self::BUILTIN[$key][1] === 'check') {
                $term->update([$key => $on]);

                return;
            }
            $days = (int) \App\Support\Money::rubles($value);
            if ($on && ($days < 1 || $days > 365)) {
                throw ValidationException::withMessages(['value' => 'Дней: от 1 до 365']);
            }
            $term->update([$key => $on ? $days : null]);

            return;
        }
        $condition = B2bCondition::where('vendor_id', $vendor->id)->findOrFail((int) substr($key, 1));
        if ($on && $condition->kind === 'value' && ($value === '' || mb_strlen($value) > 60)) {
            throw ValidationException::withMessages(['value' => 'Впишите значение, до 60 знаков']);
        }
        $extras = (array) $term->extras;
        if ($on) {
            $extras[(string) $condition->id] = $condition->kind === 'value' ? $value : true;
        } else {
            unset($extras[(string) $condition->id]);
        }
        $term->update(['extras' => $extras ?: null]);
    }

    /** «+ Условие»: название, галочка или со значением, у каких вариантов отмечено (у значения — пусто до первой клетки). */
    public function create(Vendor $vendor, string $name, string $kind, array $termIds): B2bCondition
    {
        return DB::transaction(function () use ($vendor, $name, $kind, $termIds) {
            $condition = B2bCondition::create(['vendor_id' => $vendor->id, 'name' => trim($name), 'kind' => $kind === 'value' ? 'value' : 'check',
                'position' => (int) B2bCondition::where('vendor_id', $vendor->id)->max('position') + 1]);
            if ($condition->kind === 'check') {
                foreach (B2bTerm::where('vendor_id', $vendor->id)->whereIn('id', array_map('intval', $termIds))->get() as $term) {
                    $term->update(['extras' => [...(array) $term->extras, (string) $condition->id => true]]);
                }
            }

            return $condition;
        });
    }

    public function rename(B2bCondition $condition, string $name): void
    {
        $condition->update(['name' => trim($name)]);
    }

    /** Удалить условие — и отметки у вариантов. Снимки у предложений остаются как были. */
    public function delete(B2bCondition $condition): void
    {
        DB::transaction(function () use ($condition) {
            foreach (B2bTerm::where('vendor_id', $condition->vendor_id)->get() as $term) {
                $extras = (array) $term->extras;
                if (array_key_exists((string) $condition->id, $extras)) {
                    unset($extras[(string) $condition->id]);
                    $term->update(['extras' => $extras ?: null]);
                }
            }
            $condition->delete();
        });
    }
}
