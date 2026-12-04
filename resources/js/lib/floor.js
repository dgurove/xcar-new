// Закупочная от оценочной — то же правило, что `Offers\Pricing` на сервере: ступени (`Pricing::RULES`) приходят
// значением контроллера (`data-…-rules-value`), своей копии здесь нет. Ступень: [оценочная меньше, плюс ₽, плюс %].

export const ceilThousand = (n) => Math.ceil(Math.round(n * 100) / 100 / 1000) * 1000;

const step = (value, rules) => rules.find(([below]) => below === null || value < below) ?? rules.at(-1);

// Без наценки — сама оценочная, без округления (как `Pricing::floorFrom`).
export function floorFrom(value, rules) {
    const [, add, pct, pick] = step(value, rules);
    if (!add && !pct) return value;
    // «150 000 ₽ или 8 %, что меньше / больше» (матрица B2B, 01.12.2026) — одна из двух надбавок, как `Pricing::floorFrom`.
    const byRub = value + add, byPct = value + (value * pct) / 100;
    // Минус — скидка к оценочной («Отказные», 04.12.2026), ниже нуля не уходит.
    return Math.max(0, ceilThousand(pick === 'min' ? Math.min(byRub, byPct) : pick === 'max' ? Math.max(byRub, byPct) : value + add + (value * pct) / 100));
}

export function markup(value, rules, rub) {
    const [, add, pct, pick] = step(value, rules);
    const usePct = pick && add && pct ? (pick === 'min' ? (value * pct) / 100 <= add : (value * pct) / 100 >= add) : !!pct;
    const sign = (n) => (n < 0 ? '−' : '+');
    return usePct ? `${sign(pct)}${String(Math.abs(pct)).replace('.', ',')}%` : `${sign(add)}${rub(Math.abs(add))}`;
}
