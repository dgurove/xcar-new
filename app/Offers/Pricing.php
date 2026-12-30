<?php

namespace App\Offers;

use App\Support\Money;
use App\Vendors\B2bTerm;
use App\Vendors\Vendor;

/**
 * Цены предложения из сумм — одна дверь (26.10.2026, приборка: правило закупочной жило в `Park\Sale`, двух JS-контроллерах
 * и `floorLabel`, округление до тысячи — в четырёх местах, порог «обрывок, а не цена» — в двух константах).
 *
 * Закупочная из оценочной (владелец, 04.10.2026): до 500 000 — плюс 50 000, до 2 000 000 — плюс 10 %, дальше плюс 200 000;
 * вверх до тысячи. Ступени — `RULES`, их же получает браузер (`data-floor-rules`, `lib/floor.js`), своей копии там нет.
 *
 * Сумма неизвестного рода (СМС, текст, лот Мигторга) — оценочная только у вендора с «Закупочная от оценочной»
 * (`vendors.floor_by_value`, Альфа), у остальных это сама закупочная — `fromAmount`.
 *
 * Ступени — у предложения (07.11.2026, владелец: поставщик «регулирует диапазоны, меняет значения и добавляет новые, для
 * каждого предложения индивидуально»): `offers.floor_rules` → условие B2B вендора по умолчанию (`B2bTerm`, 01.12.2026: условия
 * ставим мы, страховая выбирает) → прежние `vendors.floor_rules` → `RULES` у вендора с оценочной, иначе `FLAT` (+0, закупочная =
 * оценочная). Парковка считает по `RULES`, как прежде. Правило переоценки (`REBID`) — своё.
 */
final class Pricing
{
    /** Меньше — обрывок, а не цена машины (письмо, документ, разбор при заведении). */
    public const MIN = 10_000;

    /** Ступени наценки: [оценочная меньше, плюс рублей, плюс процентов]; последняя — без границы. */
    public const RULES = [[500_000, 50_000, 0], [2_000_000, 0, 10], [null, 200_000, 0]];

    /** Без наценки: закупочная равна оценочной (умолчание вендора без «Закупочная от оценочной»). */
    public const FLAT = [[null, 0, 0]];

    /** Больше ступеней не бывает: защита от мусора из формы. */
    public const MAX_STEPS = 12;

    /** Вверх до тысячи: 967 619 → 968 000. Округление до копеек сначала — 1.1 × 860 000 не даёт 946 000,0000001. */
    public static function ceilThousand(int|float $n): int
    {
        return (int) (ceil(round($n, 2) / 1000) * 1000);
    }

    /** Цены подсказок CRM — до 10 000 (29.12.2026, Андрей: «с округлением по 10000»). */
    public const HINT_STEP = 10_000;

    /**
     * Сколько рублей снимает скидка в процентах — доля **разницы** цены продажи и закупочной (у менеджера — заявленной), а не всей цены.
     * Одна дверь на все кнопки «−N %»: 10.10.2026 так посчитали только подтверждение менеджера, а чипы CRM (06.11.2026) завели своим
     * расчётом от всей цены — «−10 %» уводила ниже закупочной (Андрей, 29.12.2026: «процентовка должна быть не от общей суммы, а от разницы»).
     */
    public static function spreadOff(int $price, int $cost, int $percent): float
    {
        return max(0, $price - $cost) * $percent / 100;
    }

    /** Закупочная от оценочной по ступеням (без них — `RULES`). Без наценки — сама оценочная, без округления. */
    public static function floorFrom(int $value, ?array $rules = null): int
    {
        $rule = self::step($value, $rules ?? self::RULES);
        [, $add, $pct] = $rule;
        if (! $add && ! $pct) {
            return $value;
        }

        // Минус (04.12.2026, «Отказные»: закупочная ниже оценочной) — та же формула, ниже нуля не уходит.
        return max(0, self::ceilThousand(match ($rule[3] ?? null) {
            // «150 000 ₽ или 8 %, что меньше / больше» (01.12.2026, матрица B2B): одна из двух надбавок, а не сумма.
            'min' => min($value + $add, $value + $value * $pct / 100),
            'max' => max($value + $add, $value + $value * $pct / 100),
            default => $value + $add + $value * $pct / 100,
        }));
    }

    /** Надбавка ступени словами: «+50 000 ₽», «+10%», «150 000 ₽ или 8%, меньшее», скидка — «−5%», «−50 000 ₽». */
    public static function stepLabel(array $rule): string
    {
        [, $add, $pct] = $rule;
        $pick = $rule[3] ?? null;
        $minus = $add < 0 || $pct < 0;

        return match (true) {
            $pick !== null && $add && $pct => ($minus ? '−' : '').Money::rub(abs($add)).' или '.self::pct(abs($pct)).($pick === 'min' ? ', меньшее' : ', большее'),
            (bool) $pct => self::signed($pct, self::pct(abs($pct))),
            default => self::signed($add, Money::rub(abs($add))),
        };
    }

    /** «+» или «−» перед суммой (ноль — «+0 ₽»). */
    private static function signed(int|float $n, string $text): string
    {
        return ($n < 0 ? '−' : '+').$text;
    }

    private static function pct(int|float $v): string
    {
        return str_replace('.', ',', (string) $v).'%';
    }

    /**
     * Ступени предложения: свои → вендора → умолчание вендора. Вендор — моделью или id (id читаются раз на запрос).
     *
     * @return list<array{0: ?int, 1: int, 2: int|float}>
     */
    public static function rulesFor(Offer|Vendor|int|null $of): array
    {
        if ($of instanceof Offer) {
            return self::clean($of->floor_rules) ?? self::rulesFor($of->vendor_id);
        }
        if ($of instanceof Vendor) {
            $of = $of->id;
        }
        $vendor = $of ? (self::vendors()[$of] ?? null) : null;

        return self::clean($vendor['term'] ?? null) ?? self::clean($vendor['floor_rules'] ?? null)
            ?? (($vendor['floor_by_value'] ?? false) ? self::RULES : self::FLAT);
    }

    /**
     * Ступени, по которым закупочная идёт за оценочной в правке (`UpdateOffer`): свои у предложения или вендора с оценочной;
     * у остальных — прежнее общее правило `RULES` (до 07.11.2026 оно было у всех: правка оценочной модератором у
     * Т-Страхования давала ту же наценку, что у Альфы, — так и осталось). `FLAT` — только умолчание поставщика.
     */
    public static function autoRules(Offer $offer): array
    {
        return self::valued($offer) ? self::rulesFor($offer) : self::RULES;
    }

    /**
     * Закупочная у предложения считается от оценочной: вендор с оценочной (Альфа) или у предложения свои ступени —
     * их ставит поставщик на partner.xcar.ru (у него оценочная у всех вендоров).
     */
    public static function valued(Offer $offer): bool
    {
        return self::byValue($offer->vendor_id) || self::clean($offer->floor_rules) !== null;
    }

    /**
     * Ступени в порядок: строки [до, плюс ₽, плюс %], границы растут, последняя — без границы; мусор — null. Из формы
     * приходят строками с разрядами — `Money::rubles`.
     *
     * @return ?list<array{0: ?int, 1: int, 2: int|float}>
     */
    public static function clean(mixed $rules): ?array
    {
        if (is_string($rules)) {
            $rules = json_decode($rules, true);
        }
        if (! is_array($rules) || $rules === [] || count($rules) > self::MAX_STEPS) {
            return null;
        }
        $rows = [];
        foreach (array_values($rules) as $row) {
            if (! is_array($row) || count($row) < 3) {
                return null;
            }
            $row = array_values($row);
            [$below, $add, $pct] = $row;
            // Четвёртый — «что меньше» / «что больше», когда заданы и рубли, и проценты (матрица B2B, 01.12.2026).
            $pick = in_array($row[3] ?? null, ['min', 'max'], true) ? $row[3] : null;
            $below = $below === null || $below === '' ? null : Money::rubles($below);
            $add = Money::rubles($add ?? 0) ?? 0;
            $pct = is_numeric($pct = str_replace(',', '.', (string) ($pct ?? 0))) ? round((float) $pct, 2) : null;
            // Минус — скидка к оценочной (04.12.2026, «Отказные»): рубли и проценты одного знака.
            if ($pct === null || $pct < -99 || $pct > 100 || ($add < 0 && $pct > 0) || ($add > 0 && $pct < 0) || ($below !== null && $below <= 0)) {
                return null;
            }
            $pct = $pct == (int) $pct ? (int) $pct : $pct;
            $rows[] = $pick && $add && $pct ? [$below, $add, $pct, $pick] : [$below, $add, $pct];
        }
        // Последняя — «дальше»: без границы, даже если границу вписали.
        $rows[array_key_last($rows)][0] = null;
        $edges = array_column(array_slice($rows, 0, -1), 0);
        if (in_array(null, $edges, true) || $edges !== array_values(array_unique($edges)) || $edges !== self::sorted($edges)) {
            return null;
        }

        return $rows;
    }

    /** Ступени словами строкой: «до 500 000 +50 000 ₽, до 2 000 000 +10%, дальше +200 000 ₽». */
    public static function rulesLabel(array $rules): string
    {
        return implode(', ', array_map(fn ($r) => ($r[0] === null ? (count($rules) > 1 ? 'дальше ' : '') : 'до '.Money::nums($r[0]).' ')
            .self::stepLabel($r), $rules));
    }

    /**
     * Переоценка (04.11.2026, владелец; X6 № 2610041185, Альфа: «Максимальная ставка 5500000. К рассмотрению принимаются
     * предложения +5% или 50 000 руб. к максимальной ставке»): правило другое, чем при поступлении, — к новой оценочной
     * плюс 5 % или 50 000, что меньше (до миллиона — 5 %, дальше — 50 000). Ровно, без округления до тысячи (13.11.2026,
     * владелец: «прибавляет не 50 000, а 50 381» — 2 047 619 → 2 098 000 в письме Альфе): 2 047 619 → 2 097 619.
     */
    public const REBID = [50_000, 5];

    public static function rebid(int $value): int
    {
        return min(self::rebids($value));
    }

    /**
     * Оба варианта переоценки — чипами в шторке: «+50 000» и «+5%».
     *
     * @return array<string, int>
     */
    public static function rebids(int $value): array
    {
        [$add, $pct] = self::REBID;

        return ['+'.Money::nums($add) => $value + $add, "+{$pct}%" => (int) round($value * (100 + $pct) / 100)];
    }

    /** Наценка словами для письма страховой: «+50 000 ₽», «+10%». */
    public static function markup(int $value, ?array $rules = null): string
    {
        $rule = self::step($value, $rules ?? self::RULES);
        [, $add, $pct] = $rule;
        // «Что меньше / больше» — какая из двух сработала при этой сумме.
        if (($rule[3] ?? null) && $add && $pct) {
            $byPct = $value * $pct / 100;
            $pct = ($rule[3] === 'min' ? $byPct <= $add : $byPct >= $add) ? $pct : 0;
        }

        return $pct ? self::signed($pct, self::pct(abs($pct))) : self::signed($add, Money::rub(abs($add)));
    }

    /**
     * Закупочная словами для письма страховой: «756 000 ₽ (+10%)» — наценка к оценочной по правилу. Вписанная рукой (не по
     * правилу) или без оценочной — без скобок.
     */
    public static function floorLabel(?int $floor, ?int $value, ?array $rules = null): string
    {
        if (! $floor) {
            return '';
        }
        $markup = $value && $floor !== $value && $floor === self::floorFrom($value, $rules) ? self::markup($value, $rules) : null;

        return Money::rub($floor).($markup ? " ({$markup})" : '');
    }

    /** Как получена закупочная (шторка «В продажу»): `rule` — по правилу от оценочной, `value` — равна ей, `own` — своя. */
    public static function floorMode(?int $floor, ?int $value): string
    {
        return match (true) {
            ! $value => 'own',
            ! $floor, $floor === self::floorFrom($value) => 'rule',
            $floor === $value => 'value',
            default => 'own',
        };
    }

    /**
     * Закупочная после смены оценочной: пустая или посчитанная от прежней оценочной — заново от новой; вписанная рукой
     * остаётся. null — трогать не нужно.
     */
    public static function floorFor(?int $floor, ?int $was, ?int $value, ?array $rules = null, ?array $wasRules = null): ?int
    {
        $rules ??= self::RULES;
        $wasRules ??= $rules;
        if (! $value || ($value === $was && $rules === $wasRules)) {
            return null;
        }
        $auto = $floor === null || ($was && $floor === self::floorFrom($was, $wasRules));

        return $auto ? self::floorFrom($value, $rules) : null;
    }

    /** Вендор, у которого сумма страховой — оценочная, а закупочная считается от неё. */
    public static function byValue(?int $vendorId): bool
    {
        return $vendorId !== null && in_array($vendorId, self::byValueIds(), true);
    }

    /** @return list<int> */
    public static function byValueIds(): array
    {
        return array_keys(array_filter(self::vendors(), fn ($v) => $v['floor_by_value']));
    }

    /**
     * Вендоры раз на запрос: «Закупочная от оценочной», прежние свои ступени и ступени условия B2B по умолчанию (`B2bTerm`,
     * 01.12.2026: первое показанное страховой, иначе первое; с 04.12.2026 — отмеченное «По умолчанию», `B2bTerm::pick`).
     *
     * @return array<int, array{floor_by_value: bool, floor_rules: ?array, term: ?array}>
     */
    private static function vendors(): array
    {
        return once(function () {
            $terms = B2bTerm::query()->orderByRaw('(is_default and active) desc')->orderByDesc('active')->orderBy('position')->orderBy('id')->get(['vendor_id', 'floor_rules'])
                ->unique('vendor_id')->mapWithKeys(fn (B2bTerm $t) => [$t->vendor_id => $t->floor_rules]);

            return Vendor::query()->get(['id', 'floor_by_value', 'floor_rules'])
                ->mapWithKeys(fn (Vendor $v) => [$v->id => ['floor_by_value' => (bool) $v->floor_by_value, 'floor_rules' => $v->floor_rules, 'term' => $terms[$v->id] ?? null]])->all();
        });
    }

    /** Условие B2B поменялось — ступени вендоров перечитать (`B2bTerm::saved`). */
    public static function forget(): void
    {
        \Illuminate\Support\Once::flush();
    }

    /** @param list<int> $edges */
    private static function sorted(array $edges): array
    {
        sort($edges);

        return $edges;
    }

    /**
     * Сумма от страховой в цены предложения: у вендора с оценочной — оценочная и закупочная от неё, иначе закупочная.
     * markup: false — сумма уже закупочная, без надбавок (17.11.2026, Альфа «Реализация»: «по цене без надбавок»): закупочная =
     * сумма, у вендора с оценочной и оценочная та же, наценки нет.
     *
     * @return array{value?: int, floor_price: int}
     */
    public static function fromAmount(?int $vendorId, int $amount, ?Offer $offer = null, bool $markup = true): array
    {
        if (! self::byValue($vendorId)) {
            return ['floor_price' => $amount];
        }

        return ['value' => $amount, 'floor_price' => $markup ? self::floorFrom($amount, self::rulesFor($offer ?? $vendorId)) : $amount];
    }

    /**
     * Цены из письма: `$bid` — оценочная письма (ИНСАЙТ, «максимальное предложение»), закупочная от неё по ступеням вендора; `$floor` —
     * прямо названная закупочная (записка сотрудника, договор), она главнее. Обрывки меньше `MIN` не в счёт.
     *
     * @return array{value?: int, floor_price?: int}
     */
    public static function fromLetter(?int $vendorId, int $floor, int $bid): array
    {
        $set = $bid >= self::MIN ? self::fromAmount($vendorId, $bid) : [];

        return $floor >= self::MIN ? ['floor_price' => $floor] + $set : $set;
    }

    /** @return array{0: ?int, 1: int, 2: int|float} */
    private static function step(int $value, array $rules): array
    {
        foreach ($rules as $rule) {
            if ($rule[0] === null || $value < $rule[0]) {
                return $rule;
            }
        }

        return $rules[array_key_last($rules)];
    }
}
