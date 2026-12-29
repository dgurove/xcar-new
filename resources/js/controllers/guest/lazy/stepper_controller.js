import { Controller } from '@hotwired/stimulus';
import 'cally';
import { open, shut } from '../../../overlays';
import { firstNotReady } from '../../../lib/form-ready';

// Анкета по шагам (`site/pickup/form`, 21.12.2026): один вопрос на экран, «Далее» внизу, «‹» и «2 из 4» сверху. Шаг с
// `data-step-if="driver"` есть, только когда выбрано «Привезёт водитель»; иначе его поля выключены и не уходят. «Далее»
// неактивна, пока шаг не готов (`lib/form-ready.js`: та же проверка, что у `form[data-ready]`), — без красных ошибок
// (21.12.2026, владелец: «пока данные не указали — кнопка не активна вместо ошибок»); на последнем шаге — отправка.
// Ошибка сервера открывает шаг с полем. Шаг — слой истории (`overlays.js`): «Назад» браузера и свайп ведут к прошлому шагу. Обложка с
// фото — на каждом шаге (21.12.2026), `html.pickup-later` прячет только название без фото. День — календарь Cally прямо в шаге, значение — в скрытое `pickup_on`.
export default class extends Controller {
    static targets = ['step', 'back', 'count', 'next', 'legal', 'day', 'cal', 'dayError', 'month'];
    static values = { submit: String };

    connect() {
        const broken = this.stepTargets.findIndex((s) => s.querySelector('.is-invalid'));
        this.index = 0;
        this.show(broken > 0 ? this.active().indexOf(this.stepTargets[broken]) : 0);
        this.month();
    }

    // Месяц словом над сеткой: «Декабрь 2026».
    month(event) {
        if (!this.hasMonthTarget) return;
        const value = this.calTarget.value || this.dayTarget.value;
        const date = event?.detail instanceof Date ? event.detail : (value ? new Date(`${value}T12:00:00`) : new Date());
        const text = new Intl.DateTimeFormat('ru-RU', { month: 'long', year: 'numeric' }).format(date).replace(/\s*г\.?$/u, '');
        this.monthTarget.textContent = text.charAt(0).toUpperCase() + text.slice(1);
    }

    disconnect() {
        document.documentElement.classList.remove('pickup-later');
    }

    // Шаги, что есть сейчас: экран водителя — только при «Привезёт водитель».
    active() {
        const who = this.element.querySelector('input[name="who"]:checked')?.value;
        return this.stepTargets.filter((s) => !s.dataset.stepIf || s.dataset.stepIf === who);
    }

    show(index) {
        const steps = this.active();
        this.index = Math.max(0, Math.min(index, steps.length - 1));
        for (const step of this.stepTargets) {
            step.hidden = step !== steps[this.index];
            // Шаг, которого нет (везёт сам), — поля выключены: не проверяются и не уходят.
            step.querySelectorAll('input').forEach((input) => { input.disabled = !steps.includes(step); });
        }
        const last = this.index === steps.length - 1;
        this.backTarget.hidden = this.index === 0;
        this.countTarget.hidden = this.index === 0 || steps.length < 2;
        this.countTarget.textContent = `${this.index + 1} из ${steps.length}`;
        this.nextTarget.textContent = last ? this.submitValue : 'Далее';
        if (this.hasLegalTarget) this.legalTarget.hidden = !last;
        document.documentElement.classList.toggle('pickup-later', this.index > 0);
        window.scrollTo({ top: 0 });
        this.refresh();
    }

    back() {
        const from = this.index;
        shut(`pickup-step-${from}`);
        this.show(from - 1);
    }

    next(event) {
        const steps = this.active();
        const bad = firstNotReady(steps[this.index]);
        if (bad) {
            // Бледная кнопка: ничего не делать, курсор — в неготовое поле (день — календарь).
            event.preventDefault();
            (bad.type === 'hidden' ? this.calTarget : bad).focus?.({ preventScroll: true });
            return;
        }
        if (this.index < steps.length - 1) {
            event.preventDefault();
            const from = this.index;
            this.show(from + 1);
            open(`pickup-step-${this.index}`, { close: () => this.show(from) });
        }
    }

    pick() {
        this.dayTarget.value = this.calTarget.value || '';
        this.dayErrorTarget.hidden = true;
        this.dayTarget.closest('.pickup-step').querySelector('.pickup-cal')?.classList.remove('is-invalid');
        this.refresh();
    }

    // «Далее» неактивна, пока шаг не готов; исправленное поле теряет ошибку сервера.
    refresh(event) {
        const row = event?.target?.closest?.('.form-row.is-invalid');
        if (row) { row.classList.remove('is-invalid'); const note = row.querySelector('.form-row-error'); if (note) note.hidden = true; }
        const off = Boolean(firstNotReady(this.active()[this.index]));
        this.nextTarget.classList.toggle('is-off', off);
        if (off) this.nextTarget.setAttribute('aria-disabled', 'true');
        else this.nextTarget.removeAttribute('aria-disabled');
    }
}
