import { Controller } from '@hotwired/stimulus';
import { nums, rubles } from '../lib/money';

// Наценка условия B2B списком (01.12.2026, владелец выбрал макет А после «позорища» полей в ряд): строка — диапазон оценки и
// наценка текстом («500 000 – 2 000 000 ₽   +10 %»), нажатие — правка этой строки под ней: «До, ₽», «Наценка» («10 %» или
// «50 000» — знак сам, переключателя нет) и «Убрать диапазон». «+ Диапазон» — новая строка перед последней («от … ₽»).
// В форму — одно скрытое поле JSON [[до, ₽, %], …], порядок и проверку делает сервер (`Pricing::clean`).

export default class extends Controller {
    static targets = ['input', 'list'];
    static values = { rules: Array };

    connect() {
        this.rows = (this.rulesValue.length ? this.rulesValue : [[null, 0, 0]]).map(([below, add, pct]) => ({ below, pct: !!pct, amount: pct || add || 0 }));
        this.opened = null;
        this.render();
    }

    label(i) {
        const last = this.rows.length - 1;
        const from = i > 0 ? this.rows[i - 1].below : null;
        const to = this.rows[i].below;
        if (last === 0) return 'Любая оценка';
        if (i === last) return `от ${nums(from ?? 0)} ₽`;
        if (i === 0) return `до ${nums(to ?? 0)} ₽`;
        return `${nums(from ?? 0)} – ${nums(to ?? 0)} ₽`;
    }

    value(r) {
        return r.pct ? `+${String(r.amount).replace('.', ',')} %` : `+${nums(r.amount)} ₽`;
    }

    render() {
        const last = this.rows.length - 1;
        this.listTarget.innerHTML = this.rows.map((r, i) => `
            <div class="rules-item" data-index="${i}">
                <button type="button" class="row w-full text-left" data-action="rules-rows#open" aria-expanded="${this.opened === i}">
                    <span class="min-w-0 flex-1" data-label>${this.label(i)}</span>
                    <span class="nums" data-value>${this.value(r)}</span>
                    <svg class="rules-chev size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                </button>
                ${this.opened === i ? `
                <div class="rules-edit">
                    <div class="fields">
                        ${i === last ? '' : `<div class="field"><label class="field-label" for="rules-below-${i}">До, ₽</label><input id="rules-below-${i}" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" data-controller="digits" data-action="input->digits#format input->rules-rows#change" data-key="below" value="${r.below ? nums(r.below) : ''}"></div>`}
                        <div class="field"><label class="field-label" for="rules-amount-${i}">Наценка</label><input id="rules-amount-${i}" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" placeholder="50 000 или 10 %" data-action="input->rules-rows#change" data-key="amount" value="${r.pct ? `${String(r.amount).replace('.', ',')} %` : nums(r.amount)}"></div>
                    </div>
                    ${this.rows.length > 1 ? '<button type="button" class="rules-remove" data-action="rules-rows#remove">Убрать диапазон</button>' : ''}
                </div>` : ''}
            </div>`).join('');
        this.sync();
    }

    index(e) {
        return Number(e.currentTarget.closest('.rules-item').dataset.index);
    }

    open(e) {
        const i = this.index(e);
        this.opened = this.opened === i ? null : i;
        this.render();
        this.listTarget.querySelector(`.rules-item[data-index="${i}"] input`)?.focus();
    }

    change(e) {
        const r = this.rows[this.index(e)];
        const raw = e.currentTarget.value;
        if (e.currentTarget.dataset.key === 'below') {
            r.below = rubles(raw) || null;
        } else {
            r.pct = raw.includes('%');
            r.amount = r.pct ? (Number(raw.replace(',', '.').replace(/[^\d.]/g, '')) || 0) : (rubles(raw) ?? 0);
        }
        // Подписи всех строк — заново (граница одной меняет «от» следующей), поля не трогаем: курсор остаётся.
        this.listTarget.querySelectorAll('.rules-item').forEach((el, i) => {
            el.querySelector('[data-label]').textContent = this.label(i);
            el.querySelector('[data-value]').textContent = this.value(this.rows[i]);
        });
        this.sync();
    }

    add() {
        const last = this.rows.length - 1;
        const prev = this.rows[last - 1]?.below ?? 0;
        this.rows.splice(last, 0, { below: prev ? prev * 2 : 500000, pct: this.rows[last].pct, amount: this.rows[last].amount });
        this.opened = last;
        this.render();
        this.listTarget.querySelector(`.rules-item[data-index="${last}"] input`)?.focus();
    }

    remove(e) {
        this.rows.splice(this.index(e), 1);
        this.opened = null;
        this.render();
    }

    sync() {
        const last = this.rows.length - 1;
        this.inputTarget.value = JSON.stringify(this.rows.map((r, i) => [i === last ? null : r.below, r.pct ? 0 : r.amount, r.pct ? r.amount : 0]));
    }
}
