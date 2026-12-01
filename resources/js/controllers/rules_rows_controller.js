import { Controller } from '@hotwired/stimulus';
import { nums, rubles } from '../lib/money';

// Наценка условия B2B строками (01.12.2026, владелец про шкалу: «неудобный редактор, каждый диапазон должен быть отдельной
// строкой»): «до [граница] + [наценка] [₽ | %] ×», последняя — «дальше», «+ Диапазон» — строка перед последней. В форму — одно
// скрытое поле JSON [[до, ₽, %], …], порядок и проверку делает сервер (`Pricing::clean`). Строки рисует контроллер из `rules`.

export default class extends Controller {
    static targets = ['input', 'list'];
    static values = { rules: Array };

    connect() {
        this.rows = (this.rulesValue.length ? this.rulesValue : [[null, 0, 0]]).map(([below, add, pct]) => ({ below, unit: pct ? 'pct' : 'rub', amount: pct || add || 0 }));
        this.render();
    }

    render() {
        const last = this.rows.length - 1;
        this.listTarget.innerHTML = '';
        this.rows.forEach((r, i) => {
            const row = document.createElement('div');
            row.className = 'rules-row';
            row.innerHTML = `
                ${i === last
                    ? '<span class="rules-row-to">дальше</span>'
                    : `<label class="rules-row-cell"><span>до</span><input type="text" inputmode="decimal" autocomplete="off" class="nums" aria-label="Граница диапазона, ₽" data-controller="digits" data-action="input->digits#format input->rules-rows#change" data-key="below" value="${r.below ? nums(r.below) : ''}"></label>`}
                <label class="rules-row-cell"><span>+</span><input type="text" inputmode="decimal" autocomplete="off" class="nums" aria-label="Наценка" ${r.unit === 'rub' ? 'data-controller="digits" data-digits-decimals-value="0" data-action="input->digits#format input->rules-rows#change"' : 'data-action="input->rules-rows#change"'} data-key="amount" value="${r.amount ? (r.unit === 'rub' ? nums(r.amount) : String(r.amount).replace('.', ',')) : ''}"></label>
                <span class="rules-row-unit" role="group" aria-label="Рубли или проценты">
                    <button type="button" data-unit="rub" aria-pressed="${r.unit === 'rub'}" data-action="rules-rows#unit">₽</button>
                    <button type="button" data-unit="pct" aria-pressed="${r.unit === 'pct'}" data-action="rules-rows#unit">%</button>
                </span>
                <button type="button" class="rules-row-remove" aria-label="Убрать диапазон" data-action="rules-rows#remove" ${this.rows.length > 1 ? '' : 'hidden'}>×</button>`;
            row.dataset.index = i;
            this.listTarget.append(row);
        });
        this.sync();
    }

    index(e) {
        return Number(e.currentTarget.closest('.rules-row').dataset.index);
    }

    change(e) {
        const r = this.rows[this.index(e)];
        const raw = e.currentTarget.value;
        if (e.currentTarget.dataset.key === 'below') r.below = rubles(raw) || null;
        else r.amount = r.unit === 'pct' ? (Number(raw.replace(',', '.').replace(/[^\d.]/g, '')) || 0) : (rubles(raw) ?? 0);
        this.sync();
    }

    unit(e) {
        const r = this.rows[this.index(e)];
        r.unit = e.currentTarget.dataset.unit;
        this.render();
    }

    add() {
        const last = this.rows.length - 1;
        const prev = this.rows[last - 1]?.below ?? 0;
        this.rows.splice(last, 0, { below: prev ? prev * 2 : 500000, unit: this.rows[last].unit, amount: this.rows[last].amount });
        this.render();
        this.listTarget.querySelectorAll('.rules-row')[last]?.querySelector('input')?.focus();
    }

    remove(e) {
        this.rows.splice(this.index(e), 1);
        this.render();
    }

    sync() {
        const last = this.rows.length - 1;
        this.inputTarget.value = JSON.stringify(this.rows.map((r, i) => [i === last ? null : r.below, r.unit === 'rub' ? r.amount : 0, r.unit === 'pct' ? r.amount : 0]));
    }
}
