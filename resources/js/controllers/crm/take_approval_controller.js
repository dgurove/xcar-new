import { Controller } from '@hotwired/stimulus';

// «Согласовать с Андреем» (07.12.2026, `x-route.take-approval-sheet`): шторку открывает событие с адресом и полями нажатой формы
// («Беру в работу» за менеджера, «Уже согласился», «Берёт» доп. просьбы). Форма шторки уходит туда же с комментарием — сервер
// вместо ответа за менеджера заводит просьбу согласовать (`Offers\TakeApprovals`).
export default class extends Controller {
    static targets = ['form', 'hidden', 'label'];

    fill(event) {
        const { url, label, fields } = event.detail || {};
        if (!url) return;
        this.formTarget.action = url;
        if (label && this.hasLabelTarget) this.labelTarget.textContent = `«${label}»`;
        // Поля нажатой формы: `for=manager`, `then_take=1`, `skip_precheck`, `decision=take` — строкой «ключ=значение&…».
        this.hiddenTarget.replaceChildren(...Array.from(new URLSearchParams(fields || ''), ([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            return input;
        }));
    }
}
