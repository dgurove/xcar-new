import { Controller } from '@hotwired/stimulus';
import { QrScanner } from '../../../qr/scanner';
import { haptic } from '../../../qr/haptics';
import { confirmSheet } from '../../../confirm';
import { post } from '../../../lib/http';
import { icon } from '../../../lib/icon';

// Выдача по QR в деле ТС: «Сканировать QR» открывает сканер, прочитанный код проверяет сервер (`/cars/{id}/pass-check`),
// ответ рисуется карточкой на месте кнопки: иконка в круге, заголовок, человек, пояснение, справа «сканировать снова».
// Код подошёл — в форму встаёт скрытое `pass`, внизу шага появляется «Выдать». Страховая не подтвердила — оранжевая
// карточка и «Подтвердила устно, выдаю». Код из адреса (?pass=, отсканировали камерой телефона) проверяется сразу.
// Значок итога — смыслом (`lib/icon.js`); ожидание — кольцо, не значок. Тот же контроллер — приём по QR в окне приёма
// (21.12.2026, `park/act/intake`: проверка с `kind=intake`, «Принять без QR» — `without`, прячется, когда код подошёл).
const ICONS = {
    open: icon('done', '', 'bold'),
    urgent: icon('wait'),
    danger: icon('close', '', 'bold'),
    // не значок: крутящееся кольцо ожидания
    wait: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="qr-result-spin"><path d="M12 3a9 9 0 1 0 9 9"/></svg>',
    again: icon('scan'),
};

export default class extends Controller {
    static targets = ['pass', 'confirm', 'result', 'scan', 'submit', 'without'];
    static values = { checkUrl: String, preset: String };

    connect() {
        if (this.presetValue) this.check(this.presetValue);
    }

    open() {
        new QrScanner({ onScan: (text) => this.check(text) }).open();
    }

    async confirmOrally(event) {
        if (!(await confirmSheet('Страховая подтвердила покупателя устно?', { submitter: event.currentTarget }))) return;
        this.confirmTarget.value = '1';
        this.ready({ ...this.last, title: 'Подтверждено устно' });
    }

    async check(text, confirm = false) {
        this.scanTarget.hidden = true;
        this.render('wait', 'Проверяю код…');
        // Устаревший токен post обновляет сам; обрыв и ошибку сервера он называет тостом, карточка — что делать дальше.
        const response = await post(this.checkUrlValue, { code: text, confirm });
        const data = await response?.json().catch(() => null);
        if (!data) {
            this.scanTarget.hidden = false;
            this.render('danger', 'Код не проверен, можно повторить');
            haptic('error');
            return;
        }
        this.last = data;
        if (data.status === 'ok') { haptic('success'); this.ready(data); return; }
        haptic('error');
        this.passTarget.value = '';
        this.submitTargets.forEach((b) => { b.hidden = true; });
        this.withoutTargets.forEach((b) => { b.hidden = false; });
        if (data.status === 'unconfirmed') {
            this.scanTarget.hidden = true;
            this.render('urgent', data, '<button type="button" class="btn btn-s btn-accent mt-3" data-action="qr-release#confirmOrally">Подтвердила устно, выдаю</button>');
            this.passTarget.value = data.code;
            return;
        }
        // Не тот код: главное — сканировать другой, поэтому большая кнопка возвращается над карточкой.
        this.scanTarget.hidden = false;
        this.render('danger', data, data.url ? `<a href="${data.url}" class="btn btn-s btn-quiet mt-3">Открыть то ТС</a>` : '');
    }

    ready(data) {
        this.passTarget.value = data.code;
        this.render('open', data);
        this.scanTarget.hidden = true;
        this.submitTargets.forEach((b) => { b.hidden = false; });
        this.withoutTargets.forEach((b) => { b.hidden = true; });
    }

    // «Принять без QR»: прочитанный код в форму не идёт.
    without() {
        this.passTarget.value = '';
    }

    // Карточка итога: иконка тона, заголовок, человек (или ТС), пояснение; справа — сканировать снова.
    render(tone, data, extra = '') {
        const { title, person, text } = typeof data === 'string' ? { title: data } : data;
        const box = this.resultTarget;
        box.hidden = false;
        box.className = `qr-result qr-result--${tone} mt-3`;
        box.innerHTML = `<span class="qr-result-icon">${ICONS[tone]}</span><div class="qr-result-body"></div>`;
        const body = box.querySelector('.qr-result-body');
        for (const [cls, value] of [['qr-result-title', title], ['qr-result-person', person], ['qr-result-text', text]]) {
            if (!value) continue;
            const el = document.createElement('div');
            el.className = cls;
            el.textContent = value;
            body.append(el);
        }
        if (extra) body.insertAdjacentHTML('beforeend', extra);
        if (tone === 'open' || tone === 'urgent') box.insertAdjacentHTML('beforeend', `<button type="button" class="qr-result-again" data-action="qr-release#open" aria-label="Сканировать снова">${ICONS.again}</button>`);
    }
}
