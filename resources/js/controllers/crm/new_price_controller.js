import { Controller } from '@hotwired/stimulus';
import { rub, rubles } from '../../lib/money';

// Шторка «Новая цена продажи» (20.12.2026, `x-offer.new-price`): сумма на кнопке «Выставить за …», отмечена капсула, чья цена в поле
// (`aria-pressed`, как у подтверждения), ниже закупочной — сразу словами под полем и кнопка не жмётся (сервер проверит сам).
export default class extends Controller {
    static targets = ['input', 'sum', 'quick', 'error', 'note', 'submit'];
    static values = { floor: Number };

    connect() { this.update(); }

    update() {
        const value = rubles(this.inputTarget.value) ?? 0;
        const below = value > 0 && value < this.floorValue;
        this.sumTargets.forEach((t) => { t.textContent = value && !below ? ` за ${rub(value)}` : ''; });
        this.quickTargets.forEach((b) => b.setAttribute('aria-pressed', String(Number(b.dataset.amount) === value)));
        if (this.hasErrorTarget) this.errorTarget.hidden = !below;
        if (this.hasNoteTarget) this.noteTarget.hidden = below;
        this.submitTargets.forEach((b) => { b.disabled = below || !value; });
    }
}
