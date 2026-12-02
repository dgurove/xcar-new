import { Controller } from '@hotwired/stimulus';
import { openSheet } from '../sheet';
import { request, getJson } from '../lib/http';

// Оплата по СБП без ухода со страницы (02.12.2026, владелец: «как сделали бы нормальные люди»): «Оплатить» при выбранном СБП
// шлёт форму в фоне, ответ — ссылка попытки НСПК и её QR. Телефон (палец, а не ширина окна) — шторка банков: нажатие сразу
// открывает приложение банка (`bank…://qr.nspk.ru/…`), шторка ждёт; компьютер — QR в окне. Пока открыто — раз в 4 с спрашиваем
// `/pay/{code}/status`, вернулись из банка — сразу; оплачено — страница на «Оплачено». Карта — обычная отправка формы.
const touch = () => matchMedia('(pointer: coarse)').matches;
const LAST = 'pay:bank';

export default class extends Controller {
    static targets = ['form', 'dialog', 'banks', 'list', 'search', 'none', 'wait', 'bankName', 'bankLogo', 'bankLetter', 'open', 'qr', 'code'];

    connect() {
        // Последний выбранный банк — первым (у человека один-два банка).
        try {
            const last = localStorage.getItem(LAST);
            const row = last && this.hasListTarget ? this.listTarget.querySelector(`[data-schema="${last}"]`) : null;
            if (row) this.listTarget.prepend(row);
        } catch { /* без памяти — как есть */ }
        // Логотипа у НСПК нет (ВТБ) — картинку прочь, под ней буква названия.
        this.element.querySelectorAll('.pay-bank-logo img').forEach((img) => img.addEventListener('error', () => { img.hidden = true; }));
        this.onVisible = () => { if (document.visibilityState === 'visible' && this.statusUrl && this.dialogTarget.open) this.check(); };
        document.addEventListener('visibilitychange', this.onVisible);
    }

    disconnect() {
        clearTimeout(this.timer);
        document.removeEventListener('visibilitychange', this.onVisible);
    }

    async submit(e) {
        const via = this.formTarget.querySelector('input[name="via"]:checked')?.value;
        if (via !== 'sbp' || !this.hasDialogTarget) return;
        e.preventDefault();
        if (this.busy) return;
        this.busy = true;
        const button = e.submitter || this.formTarget.querySelector('button[type="submit"], button:not([type])');
        button?.setAttribute('aria-busy', 'true');
        this.fieldError(null);
        let r;
        try {
            r = await request(this.formTarget.action, { method: 'POST', body: new FormData(this.formTarget), statuses: [422, 503] });
        } finally {
            this.busy = false;
            button?.removeAttribute('aria-busy');
        }
        if (!r) return;
        const data = await r.json().catch(() => null);
        if (r.status === 422) {
            const errors = data?.errors || {};
            if (errors.email) this.fieldError(errors.email[0]);
            else window.toast?.(Object.values(errors)[0]?.[0] || 'Не получилось', 'danger');
            return;
        }
        if (r.status === 503 || !data?.url) {
            window.toast?.(data?.message || 'Оплата сейчас недоступна, попробуйте через несколько минут', 'danger');
            return;
        }
        this.url = data.url;
        this.statusUrl = data.status;
        if (touch()) {
            this.banks();
        } else {
            this.codeTarget.innerHTML = data.qr;
            this.show('qr');
        }
        openSheet(this.dialogTarget);
        this.poll();
    }

    banks() {
        if (this.hasSearchTarget) this.searchTarget.value = '';
        this.search();
        this.show('banks');
    }

    search() {
        const q = (this.hasSearchTarget ? this.searchTarget.value : '').trim().toLowerCase();
        let shown = 0;
        this.listTarget.querySelectorAll('[data-schema]').forEach((row) => {
            const hit = !q || row.dataset.name.toLowerCase().includes(q);
            row.hidden = !hit;
            if (hit) shown += 1;
        });
        this.noneTarget.hidden = shown > 0;
    }

    // Банк выбран — сразу в его приложение (в жесте нажатия, иначе iOS не откроет), шторка ждёт оплату.
    pick(e) {
        const row = e.currentTarget;
        const link = this.url?.replace(/^https:\/\//, `${row.dataset.schema}://`);
        if (!link) return;
        try { localStorage.setItem(LAST, row.dataset.schema); } catch { /* без памяти */ }
        this.bankNameTarget.textContent = row.dataset.name;
        this.bankLetterTarget.textContent = row.dataset.name.slice(0, 1);
        this.bankLogoTarget.hidden = false;
        this.bankLogoTarget.src = `/pay/banks/${row.dataset.schema}.png`;
        this.openTarget.href = link;
        this.openTarget.textContent = `Открыть ${row.dataset.name}`;
        this.show('wait');
        window.location.href = link;
    }

    show(pane) {
        this.banksTarget.hidden = pane !== 'banks';
        this.waitTarget.hidden = pane !== 'wait';
        this.qrTarget.hidden = pane !== 'qr';
    }

    poll() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.check(), 4000);
    }

    async check() {
        clearTimeout(this.timer);
        if (!this.statusUrl || !this.dialogTarget.open) return;
        const s = await getJson(this.statusUrl, { quiet: true });
        if (s && (s.paid || !s.open)) {
            window.location.reload();
            return;
        }
        this.poll();
    }

    fieldError(text) {
        const input = this.formTarget.querySelector('[name="email"]');
        const field = input?.closest('.field');
        if (!field) return;
        field.querySelectorAll('.field-error[data-pay-error]').forEach((n) => n.remove());
        field.classList.toggle('field-invalid', !!text);
        if (!text) return;
        const p = Object.assign(document.createElement('p'), { className: 'field-error', textContent: text });
        p.dataset.payError = '';
        field.append(p);
        input.focus();
    }
}
