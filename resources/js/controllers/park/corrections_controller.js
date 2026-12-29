import { Controller } from '@hotwired/stimulus';
import { closeSheet } from '../../sheet';

// Правки страховой к отчёт-акту (`park.money.corrections`, 04.12.2026): разделы переключаются без отключения полей (отмеченное
// во всех разделах уходит формой), на кнопках — сколько внесём и с чем не согласны; «Не согласны» — ответ в ветку под письмом
// с перечнем снятых денежных правок (`MailController::reply` `text`).
export default class extends Controller {
    static targets = ['pane', 'go', 'no'];
    static values = { reply: String, pane: String };

    connect() {
        this.count();
    }

    tab(event) {
        this.paneTargets.forEach((p) => { p.hidden = p.dataset.key !== event.currentTarget.value; });
    }

    count() {
        const boxes = [...this.element.querySelectorAll('input[name="ids[]"]')];
        const on = boxes.filter((b) => b.checked).length;
        const off = boxes.filter((b) => !b.checked && b.dataset.say).length;
        this.goTarget.textContent = on ? `Внести ${on}` : 'Внести';
        this.goTarget.disabled = on === 0;
        this.noTarget.textContent = off ? `Не согласны ${off}` : 'Не согласны';
        this.noTarget.hidden = off === 0;
    }

    async disagree() {
        const lines = [...this.element.querySelectorAll('input[name="ids[]"][data-say]')].filter((b) => !b.checked).map((b) => b.dataset.say);
        if (!lines.length) return;
        const text = `Добрый день.\nНе согласны:\n${lines.join('\n')}`;
        const url = `${this.replyValue}?text=${encodeURIComponent(text)}`;
        const dialog = this.element.closest('dialog');
        if (dialog) await closeSheet(dialog);
        const pane = document.getElementById(this.paneValue);
        if (pane) pane.src = url;
        else window.dispatchEvent(new CustomEvent('letters:open', { detail: { url } }));
    }
}
