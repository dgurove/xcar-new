import { Controller } from '@hotwired/stimulus';
import { confirmSheet } from '../confirm';

// «Спросить менеджера» (Альфа, после «Поставщик согласовал»): шторка с третьей кнопкой «Уже согласился» (28.10.2026,
// владелец: «для случаев, когда он мне уже устно подтвердил»). Она шлёт ту же форму с then_take=1 — сервер сразу жмёт за
// менеджера «Беру в работу» (`RouteController::exit`).
export default class extends Controller {
    static targets = ['take'];
    // «Уже согласился» нет, пока ждём согласования админа (`take: false`). Модератор (07.12.2026, `Offers\TakeApprovals`): `approve` —
    // событие шторки «Согласовать с Андреем», «Уже согласился» открывает её с полями формы; `warn` — менеджер с `staff_takes`
    // (Сахиб): модератор жмёт сам, но сначала «Вы уверены?» (`Warnings::takeFor`).
    static values = { take: { type: Boolean, default: true }, approve: String, warn: String };

    async ask(event) {
        // Наша же отправка после ответа — пропускаем (requestSubmit снова зовёт submit).
        if (this.sending) return;
        event.preventDefault();
        const answer = await confirmSheet('Поставщик согласовал. Спросить менеджера?', {
            form: this.element,
            label: 'Спросить менеджера',
            danger: false,
            text: 'Ответ — до 17:00 завтра, поставщику пока ничего не уходит.' + (this.takeValue ? ' Менеджер уже согласился — дальше сразу, без вопроса' : ''),
            ...(this.takeValue ? { alt: { label: 'Уже согласился' } } : {}),
        });
        if (!answer) return;
        if (answer === 'alt' && this.approveValue) {
            const fields = new URLSearchParams(new FormData(this.element));
            fields.delete('_token');
            fields.set('then_take', '1');
            window.dispatchEvent(new CustomEvent(this.approveValue, { detail: { url: this.element.action, label: 'Беру в работу', fields: fields.toString() } }));
            return;
        }
        if (answer === 'alt' && this.warnValue && !(await confirmSheet('Вы уверены?', { label: 'Да, беру в работу', cancel: 'Ещё подумаю', danger: false, text: this.warnValue }))) return;
        this.takeTarget.value = answer === 'alt' ? '1' : '';
        // requestSubmit зовёт submit синхронно: флаг живёт ровно на эту отправку и не застревает, если её проглотили.
        this.sending = true;
        try { this.element.requestSubmit(); } finally { this.sending = false; }
    }
}
