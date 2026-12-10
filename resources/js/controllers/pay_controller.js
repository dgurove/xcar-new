import { Controller } from '@hotwired/stimulus';
import { openSheet } from '../sheet';
import { request, getJson } from '../lib/http';

// Оплата по СБП без ухода со страницы (02.12.2026, владелец: «как сделали бы нормальные люди»): «Оплатить» при выбранном СБП
// шлёт форму в фоне, ответ — ссылка попытки НСПК и её QR. Телефон (палец, а не ширина окна) — шторка банков: нажатие сразу
// открывает приложение банка (`bank…://qr.nspk.ru/…`), шторка ждёт; компьютер — QR в окне. Пока открыто — раз в 4 с спрашиваем
// `/pay/{code}/status`, вернулись из банка — сразу; оплачено — страница на «Оплачено». Карта и ЮKassa — обычная отправка формы.
// SberPay (05.12.2026) — заказ шлюза в фоне, дальше SDK Сбера (`vendor/sberpay-widget`, грузится только здесь) уводит страницу на
// оплату Сбера и возвращает на `/pay/{code}?back=1`; SDK не загрузился или не увёл — страница оплаты шлюза, SberPay там тоже есть.
const touch = () => matchMedia('(pointer: coarse)').matches;
const LAST = 'pay:bank';

export default class extends Controller {
    static values = { sdk: String };

    static targets = ['form', 'dialog', 'banks', 'list', 'search', 'none', 'wait', 'bankName', 'bankLogo', 'bankLetter', 'open', 'missed', 'saveQr', 'qr', 'code', 'done', 'mailRow', 'mailField', 'sum'];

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
        // Сменили способ — крупная сумма прокручивается к сумме способа (`data-sum` строки: картой, SberPay, ЮKassa — с надбавкой).
        this.onWay = (e) => { if (e.target.name === 'via' && this.hasSumTarget && e.target.dataset.sum) this.roll(e.target.dataset.sum); };
        this.formTarget.addEventListener('change', this.onWay);
        // Вернулись «Назад» со страницы оплаты (страница из кэша) — крутилка в кнопке гаснет.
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
        this.disarm();
        document.removeEventListener('visibilitychange', this.onVisible);
        window.removeEventListener('pageshow', this.onShow);
    }

    button() {
        return this.formTarget.querySelector('button[type="submit"], button:not([type])');
    }

    /**
     * Сумма как счётчик (владелец: «быстро прокручивалась и зеленела, когда меняется»): каждая цифра — окошко со столбиком
     * 0–9, столбик едет от прежней цифры того же разряда (считая справа) к новой, справа налево с задержкой; ширина окошка
     * едет под ширину цифры — цифры остаются пропорциональными. Новый разряд въезжает с нулевой ширины. Пока едет — лайм;
     * в конце — снова обычный текст (выделение и диктор читают сумму, а не столбики).
     */
    roll(text) {
        const el = this.sumTarget;
        const old = this.shown ?? el.textContent.trim();
        if (!text || text === old) return;
        this.shown = text;
        clearTimeout(this.rollDone);
        const widths = this.digitWidths ??= this.measureDigits();
        const was = [...old];
        const now = [...text];
        const box = document.createElement('span');
        box.className = 'pay-roll';
        box.setAttribute('aria-hidden', 'true');
        const moves = [];
        let order = 0;
        for (let i = now.length - 1; i >= 0; i -= 1) {
            const ch = now[i];
            const prev = was[was.length - (now.length - i)];
            if (!/\d/.test(ch)) {
                const s = Object.assign(document.createElement('span'), { className: 'pay-roll-s', textContent: ch });
                box.prepend(s);
                continue;
            }
            const from = /\d/.test(prev ?? '') ? Number(prev) : null;
            const to = Number(ch);
            const col = document.createElement('span');
            col.className = 'pay-roll-d';
            col.style.width = `${from === null ? 0 : widths[from]}px`;
            const strip = document.createElement('span');
            strip.className = 'pay-roll-strip';
            strip.style.transform = `translateY(${-1.1 * (from ?? to)}em)`;
            for (let d = 0; d < 10; d += 1) strip.append(Object.assign(document.createElement('span'), { textContent: String(d) }));
            col.append(strip);
            box.prepend(col);
            const delay = `${order * 35}ms`;
            col.style.transitionDelay = delay;
            strip.style.transitionDelay = delay;
            order += 1;
            moves.push(() => { col.style.width = `${widths[to]}px`; strip.style.transform = `translateY(${-1.1 * to}em)`; });
        }
        const said = Object.assign(document.createElement('span'), { className: 'sr-only', textContent: text });
        el.replaceChildren(box, said);
        el.classList.remove('is-rolled');
        void el.offsetWidth;
        el.classList.add('is-rolled');
        requestAnimationFrame(() => requestAnimationFrame(() => moves.forEach((m) => m())));
        this.rollDone = setTimeout(() => { if (this.shown === text) el.textContent = text; }, 500 + order * 35 + 150);
    }

    // Ширины цифр шрифта суммы — один раз: окошко цифры принимает ширину своей цифры.
    measureDigits() {
        const probe = document.createElement('span');
        probe.className = 'pay-roll-probe';
        this.sumTarget.append(probe);
        const widths = [];
        for (let d = 0; d < 10; d += 1) {
            probe.textContent = String(d);
            widths.push(probe.getBoundingClientRect().width);
        }
        probe.remove();
        return widths;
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
        const sber = via === 'sberpay';
        if (!sber && (via !== 'sbp' || !this.hasDialogTarget)) {
            // Карта и ЮKassa — обычная отправка на их страницу: в кнопке крутилка, пока уходим.
            if (!e.defaultPrevented) (e.submitter || this.button())?.setAttribute('aria-busy', 'true');
            return;
        }
        e.preventDefault();
        if (this.busy) return;
        const button = e.submitter || this.button();
        const data = await this.post(button, sber ? 'invoice' : 'url');
        if (!data) return;
        if (sber) {
            this.sberpay(data, button);
            return;
        }
        this.url = data.url;
        this.nspk = data.nspk;
        this.nspkSvg = data.nspk_svg;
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

    // «Оплатить» в фоне (`PayController::go`): ответ с ключом `key` — данные попытки; ошибка почты — под полем, прочее — тостом.
    async post(button, key) {
        this.busy = true;
        button?.setAttribute('aria-busy', 'true');
        this.fieldError(null);
        let r = null;
        let data = null;
        try {
            r = await request(this.formTarget.action, { method: 'POST', body: new FormData(this.formTarget), statuses: [422, 503] });
            data = r ? await r.json().catch(() => null) : null;
        } finally {
            this.busy = false;
            button?.removeAttribute('aria-busy');
        }
        if (!r) return null;
        if (r.status === 422) {
            const errors = data?.errors || {};
            if (errors.email) this.fieldError(errors.email[0]);
            else window.toast?.(Object.values(errors)[0]?.[0] || 'Не получилось', 'danger');
            return null;
        }
        if (r.status === 503 || !data?.[key]) {
            window.toast?.(data?.message || 'Оплата сейчас недоступна, можно повторить через несколько минут', 'danger');
            return null;
        }
        return data;
    }

    /**
     * SberPay: SDK Сбера по номеру заказа шлюза (`bankInvoiceId`) уводит страницу на оплату Сбера, назад — на `back`. Не
     * загрузился, упал или за 10 с страница не ушла — страница оплаты шлюза (`fallback`). Ушли в кэш (`pagehide`) — запасной
     * переход снят: вернувшись «Назад», страница его не сделает.
     */
    async sberpay(data, button) {
        button?.setAttribute('aria-busy', 'true');
        let timer = 0;
        const away = () => clearTimeout(timer);
        const fallback = () => { away(); window.location.href = data.fallback; };
        window.addEventListener('pagehide', away, { once: true });
        timer = setTimeout(fallback, 10000);
        try {
            const { createWidget } = await import('../vendor/sberpay-widget/index.js');
            createWidget(this.sdkValue || 'PRODUCTION').open({ bankInvoiceId: data.invoice, backUrl: data.back }).catch(fallback);
        } catch {
            fallback();
        }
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

    /**
     * Ссылка в банк — как у НСПК (`qr.nspk.ru`, 03.12.2026): у банка с веб-ссылкой (`data-web`, `SbpBanks`) — она + id и запрос
     * ссылки оплаты (стоит приложение — откроется оно, нет — оплата на сайте банка), иначе схема банка `bank…://qr.nspk.ru/…`.
     */
    bankLink(row) {
        if (!this.url) return null;
        if (!row.dataset.web) return this.url.replace(/^https:\/\//, `${row.dataset.schema}://`);
        const u = new URL(this.url);
        const web = row.dataset.web;
        return `${web}${web.endsWith('/') ? '' : '/'}${u.pathname.split('/').pop()}${u.search}`;
    }

    // Банк выбран — сразу в его приложение (в жесте нажатия, иначе iOS не откроет), шторка ждёт оплату.
    pick(e) {
        const row = e.currentTarget;
        const link = this.bankLink(row);
        if (!link) return;
        try { localStorage.setItem(LAST, row.dataset.schema); } catch { /* без памяти */ }
        this.bankNameTarget.textContent = row.dataset.name;
        this.bankLetterTarget.textContent = row.dataset.name.slice(0, 1);
        // Логотип проявляется, когда загрузился; нет у НСПК (ВТБ) — видна буква.
        this.bankLogoTarget.hidden = false;
        this.bankLogoTarget.classList.remove('is-loaded');
        this.bankLogoTarget.onload = () => this.bankLogoTarget.classList.add('is-loaded');
        this.bankLogoTarget.src = `/pay/banks/${row.dataset.schema}.png`;
        this.openTarget.href = link;
        this.missedReset();
        this.show('wait');
        this.launch(link);
    }

    // «Открыть» — снова в банк тем же путём (у `<a>` веб-ссылка увела бы со страницы ожидания).
    reopen(e) {
        e.preventDefault();
        if (this.openTarget.href && !this.openTarget.href.endsWith('#')) this.launch(this.openTarget.href);
    }

    /**
     * Веб-ссылка — новой вкладкой (страница с ожиданием оплаты остаётся), схема — переходом. Схема не открыла приложение (банка
     * нет на телефоне, его сборка не знает ссылку — тогда iOS и Android молчат): страница за 2,5 с не ушла в фон — `missed`.
     */
    launch(link) {
        this.missedReset();
        // Веб-ссылка куда-то да приведёт (приложение или сайт банка) — её не сторожим.
        if (/^https:/.test(link)) {
            if (!window.open(link, '_blank')) window.location.href = link;
            return;
        }
        window.location.href = link;
        const gone = () => { if (document.hidden) this.disarm(); };
        const away = () => this.disarm();
        document.addEventListener('visibilitychange', gone);
        window.addEventListener('pagehide', away);
        this.disarm = () => {
            clearTimeout(this.missTimer);
            document.removeEventListener('visibilitychange', gone);
            window.removeEventListener('pagehide', away);
            this.disarm = () => {};
        };
        this.missTimer = setTimeout(() => {
            this.disarm();
            if (!document.hidden && this.dialogTarget.open && !this.waitTarget.hidden) this.missed();
        }, 2500);
    }

    disarm() {}

    // Не открылось: «Ждём оплату» остаётся (оплатить ещё можно), ниже — QR этой оплаты и «Скачать QR-код»; высота шторки едет.
    missed() {
        if (!this.nspk || !this.nspkSvg || !this.missedTarget.hidden) return;
        const dialog = this.dialogTarget;
        const was = dialog.getBoundingClientRect().height;
        this.saveQrTarget.innerHTML = this.nspkSvg;
        this.missedTarget.dataset.qrFilePngValue = this.nspk;
        this.missedTarget.hidden = false;
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const now = dialog.getBoundingClientRect().height;
        const ease = getComputedStyle(document.documentElement).getPropertyValue('--ease-sheet').trim() || 'ease-out';
        dialog.style.overflow = 'hidden';
        dialog.animate([{ height: `${was}px` }, { height: `${now}px` }], { duration: 300, easing: ease })
            .finished.finally(() => { dialog.style.overflow = ''; });
        this.missedTarget.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 300, easing: ease });
    }

    missedReset() {
        this.disarm();
        if (!this.hasMissedTarget) return;
        this.missedTarget.hidden = true;
    }

    // Панели шторки меняются как в Apple Pay: высота едет, новая панель въезжает сдвигом (назад к банкам — с другой стороны).
    show(pane) {
        const panes = { banks: this.banksTarget, wait: this.waitTarget, qr: this.qrTarget, done: this.doneTarget };
        const dialog = this.dialogTarget;
        const from = Object.keys(panes).find((k) => !panes[k].hidden);
        const was = dialog.open && from && from !== pane ? dialog.getBoundingClientRect().height : null;
        Object.entries(panes).forEach(([k, el]) => { el.hidden = k !== pane; });
        // Кроме списка банков — без заголовка шторки, крестик в углу.
        dialog.classList.toggle('pay-sbp--plain', pane !== 'banks');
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
        // Вкладка скрыта — не спрашиваем (забытая вкладка опрашивала бы сутками), вернулись — проверка сразу (`onVisible`).
        if (document.hidden) return this.poll();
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
