import { Controller } from '@hotwired/stimulus';
import { floorFrom, markup } from '../../lib/floor';
import { nums, rub, rubles } from '../../lib/money';

// Оценочная → закупочная прямо в форме, по правилу сервера (`Offers\Pricing`, ступени — значением `rules`). Закупочная
// пересчитывается, только пока она пустая или посчитана от прежней оценочной — вписанную рукой не трогаем. Ступени
// предложения правят диапазоны (x-offer.floor-rules, событие floor-rules:change — `rules`). Закупочная бывает и не полем,
// а итогом (`result`, у партнёра): тогда она всегда по ступеням. У партнёра ещё (08.11.2026): `button` — «Отправить»: видна,
// только когда оценочная вписана. Условия B2B (01.12.2026, `Vendors\B2bTerm`): у партнёра вместо шкалы — строки условий
// (`term` — радио со ступенями в `data-rules`, в строке своя закупочная `sum` и наценка `mark`), выбранное задаёт ступени
// итога; `label` — «Отправить 1 100 000 ₽».

export default class extends Controller {
    static targets = ['value', 'floor', 'result', 'button', 'term', 'sum', 'mark', 'label'];
    static values = { rules: Array };

    // Оценочной в форме может не быть (не Альфа, или она сверху карточки) — тогда считать нечего.
    connect() {
        this.was = this.hasValueTarget ? (rubles(this.valueTarget.value) ?? 0) : 0;
        const chosen = this.termTargets.find((t) => t.checked);
        if (chosen) this.rulesValue = JSON.parse(chosen.dataset.rules);
        this.show();
    }

    pick(e) {
        this.rulesValue = JSON.parse(e.currentTarget.dataset.rules);
        this.show();
    }

    sync() {
        this.apply(this.rulesValue);
    }

    rules(e) {
        this.apply(e.detail.rules);
    }

    apply(rules) {
        const wasRules = this.rulesValue;
        this.rulesValue = rules;
        this.show();
        if (!this.hasValueTarget || !this.hasFloorTarget) return;
        const value = rubles(this.valueTarget.value) ?? 0;
        const floor = rubles(this.floorTarget.value) ?? 0;
        const auto = !floor || (this.was && floor === floorFrom(this.was, wasRules));
        this.was = value;
        if (!value || !auto) return;
        this.floorTarget.value = nums(floorFrom(value, rules));
        this.floorTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    show() {
        if (!this.hasValueTarget) return;
        const value = rubles(this.valueTarget.value) ?? 0;
        if (this.hasResultTarget) this.resultTarget.textContent = value ? rub(floorFrom(value, this.rulesValue)) : '';
        this.buttonTargets.forEach((b) => { b.hidden = !value; });
        this.termTargets.forEach((t, i) => {
            const rules = JSON.parse(t.dataset.rules);
            if (this.sumTargets[i]) this.sumTargets[i].textContent = value ? rub(floorFrom(value, rules)) : '';
            if (this.markTargets[i]) {
                const word = value || rules.length === 1 ? markup(value || 1, rules, rub) : '';
                this.markTargets[i].textContent = word;
                this.markTargets[i].hidden = !word;
            }
        });
        this.labelTargets.forEach((l) => { l.textContent = value ? `Отправить ${rub(floorFrom(value, this.rulesValue))}` : 'Отправить'; });
    }
}
