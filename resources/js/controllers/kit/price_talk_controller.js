import { Controller } from '@hotwired/stimulus';
import { rub, rubles } from '../../lib/money';

// Шторки «Новая цена сделки», «Контрпредложение» и «Назвать цену» (28.12.2026, `x-deal.price-talk-sheet`, `x-deal.price-name-sheet`):
// сумма на кнопке, пределы — сразу словами под полем. `min` — закупочная (у менеджера её нет вовсе), `max` — цена должна быть ниже,
// `over` — выше цены менеджера; `empty` — слово кнопки с пустым полем, без него пустое не отправить.
export default class extends Controller {
    static targets = ['input', 'error', 'submit'];
    static values = { min: Number, over: Number, max: Number, empty: String };

    connect() { this.update(); }

    update() {
        const price = rubles(this.inputTarget.value) ?? 0;
        const bad = !price ? '' : this.minValue && price < this.minValue ? `Не ниже закупочной ${rub(this.minValue)}`
            : price >= this.maxValue ? `Ниже ${rub(this.maxValue)}`
                : this.overValue && price <= this.overValue ? `Выше ${rub(this.overValue)}` : '';
        this.errorTarget.hidden = !bad;
        this.errorTarget.textContent = bad;
        this.submitTarget.disabled = Boolean(bad) || (!price && !this.emptyValue);
        this.submitTarget.textContent = price ? `Предложить ${rub(price)}` : this.emptyValue || 'Предложить';
    }
}
