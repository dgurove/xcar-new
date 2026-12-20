<?php

namespace App\Vendors\Actions;

use App\Support\Plural;
use App\Vendors\B2bTerm;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Условия варианта B2B (01.12.2026, владелец: «как удобнее вводить дополнительные приколюхи текстовые»). С 04.12.2026 у каждого
 * варианта свой перечень (начальник: «у каждого сценария свой перечень условий», «у каждого крестик, а не только у новых»): в
 * списке — только то, что у варианта есть, «×» убирает у него, «+ Условие» добавляет ему. Встроенные — колонки варианта
 * (`final_price`, `no_auction` — галочки; `binding_days`, `pay_days`, `pickup_days` — дни), свои — списком в `B2bTerm::extras`
 * (`[{name, value}]` по порядку; ключ строки — «x{номер}»).
 */
final class SaveB2bConditions
{
    /** Встроенные: ключ колонки варианта => [название, вид]. */
    public const BUILTIN = [
        'final_price' => ['Без переоценок', 'check'],
        'no_auction' => ['Без торгов', 'check'],
        'binding_days' => ['Срок обязывающего', 'days'],
        'pay_days' => ['Оплата', 'workdays'],
        'pickup_days' => ['Вывоз', 'days'],
    ];

    /**
     * Что у варианта есть, по порядку: встроенные, затем свои — ключ, название, вид, значение словами.
     *
     * @return list<array{key: string, name: string, kind: string, value: ?string, raw: mixed}>
     */
    public static function rows(B2bTerm $term): array
    {
        $rows = [];
        foreach (self::BUILTIN as $key => [$name, $kind]) {
            if ($text = self::builtin($term, $key)) {
                $rows[] = ['key' => $key, 'name' => $name, 'kind' => $kind, 'value' => $text, 'raw' => $term->{$key}];
            }
        }
        foreach (B2bTerm::own($term->extras) as $i => $c) {
            $rows[] = ['key' => 'x'.$i, 'name' => $c['name'], 'kind' => 'own', 'value' => $c['value'], 'raw' => $c['value']];
        }

        return $rows;
    }

    /** Встроенные, которых у варианта ещё нет: «+ Условие». @return array<string, array{0: string, 1: string}> */
    public static function missing(B2bTerm $term): array
    {
        return array_filter(self::BUILTIN, fn ($b, $key) => self::builtin($term, $key) === null, ARRAY_FILTER_USE_BOTH);
    }

    /** Встроенное словами: «да» (галка — значком в шаблоне), «10 дней», «за 3 раб. дня», «за 30 дней»; нет — null. */
    private static function builtin(B2bTerm $term, string $key): ?string
    {
        $days = fn (int $n, bool $work = false) => $n.' '.($work ? 'раб. ' : '').Plural::of($n, ['день', 'дня', 'дней']);
        $v = $term->{$key};

        return match (self::BUILTIN[$key][1]) {
            'check' => $v ? 'да' : null,
            'workdays' => $v ? 'за '.$days((int) $v, true) : null,
            default => $v ? ($key === 'pickup_days' ? 'за ' : '').$days((int) $v) : null,
        };
    }

    /** «+ Условие»: встроенное (`key`) с днями или своё (`key` = own, название и необязательное значение). */
    public function add(B2bTerm $term, string $key, ?string $value, ?string $name = null): void
    {
        $this->edit($term, function (B2bTerm $term) use ($key, $value, $name) {
            if (isset(self::BUILTIN[$key])) {
                $this->builtinSet($term, $key, $value);

                return;
            }
            $name = trim((string) $name);
            if ($name === '' || mb_strlen($name) > 80) {
                throw ValidationException::withMessages(['name' => 'Нужно название, до 80 знаков']);
            }
            $term->extras = [...B2bTerm::own($term->extras), ['name' => $name, 'value' => self::text($value)]];
        });
    }

    /** Правка строки: дни встроенного или название и значение своего. */
    public function set(B2bTerm $term, string $key, ?string $value, ?string $name = null): void
    {
        $this->edit($term, function (B2bTerm $term) use ($key, $value, $name) {
            if (isset(self::BUILTIN[$key])) {
                $this->builtinSet($term, $key, $value);

                return;
            }
            $own = B2bTerm::own($term->extras);
            $i = self::index($key, $own);
            $name = trim((string) ($name ?? $own[$i]['name']));
            if ($name === '' || mb_strlen($name) > 80) {
                throw ValidationException::withMessages(['name' => 'Нужно название, до 80 знаков']);
            }
            $own[$i] = ['name' => $name, 'value' => self::text($value)];
            $term->extras = $own;
        });
    }

    /** «×»: убрать у варианта. Снимки у отправленных цен остаются как были. */
    public function remove(B2bTerm $term, string $key): void
    {
        $this->edit($term, function (B2bTerm $term) use ($key) {
            if (isset(self::BUILTIN[$key])) {
                $term->{$key} = self::BUILTIN[$key][1] === 'check' ? false : null;

                return;
            }
            $own = B2bTerm::own($term->extras);
            array_splice($own, self::index($key, $own), 1);
            $term->extras = $own ?: null;
        });
    }

    private function builtinSet(B2bTerm $term, string $key, ?string $value): void
    {
        if (self::BUILTIN[$key][1] === 'check') {
            $term->{$key} = true;

            return;
        }
        $days = (int) \App\Support\Money::rubles((string) $value);
        if ($days < 1 || $days > 365) {
            throw ValidationException::withMessages(['value' => 'Дней: от 1 до 365']);
        }
        $term->{$key} = $days;
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);
        if (mb_strlen($value) > 60) {
            throw ValidationException::withMessages(['value' => 'Значение не длиннее 60 знаков']);
        }

        return $value === '' ? null : $value;
    }

    /** Номер своего условия из ключа «x{номер}»; нет такого — 404. */
    private static function index(string $key, array $own): int
    {
        $i = str_starts_with($key, 'x') ? (int) substr($key, 1) : -1;
        abort_unless(isset($own[$i]), 404);

        return $i;
    }

    private function edit(B2bTerm $term, \Closure $change): void
    {
        DB::transaction(function () use ($term, $change) {
            $term = B2bTerm::whereKey($term->id)->lockForUpdate()->firstOrFail();
            $change($term);
            $term->save();
        });
    }
}
