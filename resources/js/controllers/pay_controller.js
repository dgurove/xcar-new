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
    static targets = ['form', 'dialog', 'banks', 'list', 'search', 'none', 'wait', 'bankName', 'bankLogo', 'bankLetter', 'open', 'qr', 'code', 'done', 'mailRow', 'mailField'];

    connect() {
        // Последний выбранный банк — первым (у человека один-два банка).
        try {
            const last = localStorage.getItem(LAST);
            const row = last && this.hasListTarget ? this.listTarget.querySelector(`[data-schema="${last}"]`) : null;
            if (row) this.listTarget.prepend(row);
        } catch { /* без памяти — как есть */ }
        // Логотипа у НСПК нет (ВТБ) — картинку прочь, под ней буква названия.
        // Пока логотип грузится, его нет (белый квадрат на месте картинки выглядел пустым), загрузился — проявляется.
        this.element.querySelectorAll('.pay-bank-logo img').forEach((img) => {
            img.addEventListener('error', () => { img.hidden = true; });
            if (img.complete && img.naturalWidth) img.classList.add('is-loaded');
            else img.addEventListener('load', () => img.classList.add('is-loaded'), { once: true });
        });
        this.onVisible = () => { if (document.visibilityState === 'visible' && this.statusUrl && this.dialogTarget.open) this.check(); };
        document.addEventListener('visibilitychange', this.onVisible);
        // «Оплатить» неактивна, пока почта не похожа на настоящую (02.12.2026, владелец: «не давать кликать и выдавать ошибку»).
        this.onMail = () => this.gate();
        for (const type of ['input', 'change', 'focusout']) this.formTarget.addEventListener(type, this.onMail);
        // Вернулись «Назад» с ЮKassa (страница из кэша) — крутилка в кнопке гаснет.
        this.onShow = () => { this.button()?.removeAttribute('aria-busy'); this.gate(); };
        window.addEventListener('pageshow', this.onShow);
        this.gate();
        // Отсканировали QR с компьютера (`?sbp=pick`): почта уже есть — сразу шторка банков, банк открывает нажатие по нему.
        const url = new URL(location.href);
        if (url.searchParams.get('sbp') === 'pick') {
            url.searchParams.delete('sbp');
            history.replaceState(history.state, '', url);
            const sbp = this.formTarget.querySelector('input[name="via"][value="sbp"]');
            const button = this.formTarget.querySelector('button[type="submit"], button:not([type])');
            if (sbp && button && !button.disabled) {
                sbp.checked = true;
                this.formTarget.requestSubmit();
            }
        }
    }

    disconnect() {
        clearTimeout(this.timer);
        document.removeEventListener('visibilitychange', this.onVisible);
        window.removeEventListener('pageshow', this.onShow);
    }

    button() {
        return this.formTarget.querySelector('button[type="submit"], button:not([type])');
    }

    // Строка «Чек на …» — нажатие открывает поле почты.
    editMail() {
        this.mailRowTarget.closest('.list').hidden = true;
        this.mailFieldTarget.hidden = false;
        this.formTarget.querySelector('[name="email"]')?.focus();
    }

    // Крестик в поле почты: пусто, фокус в поле, «Оплатить» снова неактивна.
    clearMail() {
        const input = this.formTarget.querySelector('[name="email"]');
        if (!input) return;
        input.value = '';
        input.focus();
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    gate() {
        const input = this.formTarget.querySelector('[name="email"]');
        const button = this.button();
        if (!input || !button) return;
        button.disabled = !/^[^\s@]+@[^\s@]+\.[^\s@.]{2,}$/.test(input.value.trim());
    }

    async submit(e) {
        const via = this.formTarget.querySelector('input[name="via"]:checked')?.value;
        if (via !== 'sbp' || !this.hasDialogTarget) {
            // Карта — обычная отправка на ЮKassa: в кнопке крутилка, пока уходим.
            if (!e.defaultPrevented) (e.submitter || this.button())?.setAttribute('aria-busy', 'true');
            return;
        }
        e.preventDefault();
        if (this.busy) return;
        this.busy = true;
        const button = e.submitter || this.button();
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
        if (touch()) this.stick();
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
        this.bankLogoTarget.classList.add('is-loaded');
        this.bankLogoTarget.src = `/pay/banks/${row.dataset.schema}.png`;
        this.openTarget.href = link;
        this.openTarget.textContent = 'Открыть приложение';
        this.show('wait');
        window.location.href = link;
    }

    // Панели шторки меняются как в Apple Pay: высота едет, новая панель въезжает сдвигом (назад к банкам — с другой стороны).
    show(pane) {
        const panes = { banks: this.banksTarget, wait: this.waitTarget, qr: this.qrTarget, done: this.doneTarget };
        const dialog = this.dialogTarget;
        const from = Object.keys(panes).find((k) => !panes[k].hidden);
        const was = dialog.open && from && from !== pane ? dialog.getBoundingClientRect().height : null;
        Object.entries(panes).forEach(([k, el]) => { el.hidden = k !== pane; });
        // QR и «Оплачено» — без заголовка шторки, крестик в углу.
        dialog.classList.toggle('pay-sbp--plain', pane === 'qr' || pane === 'done');
        if (pane === 'banks' && dialog.open) this.stick();
        if (was === null || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const now = dialog.getBoundingClientRect().height;
        const ease = getComputedStyle(document.documentElement).getPropertyValue('--ease-sheet').trim() || 'ease-out';
        if (Math.abs(now - was) > 1) {
            dialog.style.overflow = 'hidden';
            dialog.animate([{ height: `${was}px` }, { height: `${now}px` }], { duration: 300, easing: ease })
                .finished.finally(() => { dialog.style.overflow = ''; });
        }
        const back = pane === 'banks';
        panes[pane].animate([{ opacity: 0, transform: `translateX(${back ? -24 : 24}px)` }, { opacity: 1, transform: 'none' }], { duration: 300, easing: ease });
    }

    // Поиск банка липнет под заголовком шторки: высота заголовка и фон — в переменные (измеряются только у открытой).
    stick() {
        const dialog = this.dialogTarget;
        const bar = dialog.querySelector('.sheet-bar');
        if (!bar) return;
        dialog.style.setProperty('--pay-bar', `${Math.max(0, bar.offsetHeight - parseFloat(getComputedStyle(bar).paddingTop))}px`);
        dialog.style.setProperty('--pay-sheet-bg', getComputedStyle(bar).backgroundColor);
    }

    poll() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.check(), 4000);
    }

    async check() {
        clearTimeout(this.timer);
        if (!this.statusUrl || !this.dialogTarget.open) return;
        const s = await getJson(this.statusUrl, { quiet: true });
        if (s?.paid) {
            // «Готово», как у Apple Pay: отметка в шторке или окне, через 1,5 с — экран «Оплачено».
            this.show('done');
            setTimeout(() => window.location.reload(), 1500);
            return;
        }
        if (s && !s.open) {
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
