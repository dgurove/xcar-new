import { Controller } from '@hotwired/stimulus';
import { keyboard } from '../../../keyboard';
import { debounce } from '../../../lib/debounce';
import { getJson, post } from '../../../lib/http';

// Поле с поиском по справочнику и созданием записи на месте.
// data-combobox-url-value — откуда брать подсказки (?q=), data-combobox-create-value —
// куда слать новое название, data-combobox-depends-value — селектор поля, чьё
// значение уходит параметром (модель зависит от марки).
export default class extends Controller {
    static targets = ['input', 'hidden', 'list'];
    static values = { url: String, create: String, depends: String, resets: String, param: { type: String, default: 'brand' }, pinned: Array };

    connect() {
        this.later = debounce(() => this.load(), 150);
        this.onDocumentClick = (e) => { if (!this.element.contains(e.target)) this.close(); };
        document.addEventListener('click', this.onDocumentClick);
        // Фокус ушёл из поля («Готово» или «Далее» на клавиатуре iPhone) — список закрывается: иначе он оставался поверх
        // соседних полей, и нажатие по «Году» под ним выбирало модель из списка (07.10.2026). Нажатие по подсказке уводит
        // фокус раньше щелчка — закрытие ждёт 150 мс, подсказка успевает выбраться. preventDefault на pointerdown у подсказки
        // нельзя: WebKit тогда не даёт щелчка от пальца.
        this.onFocusOut = (e) => {
            if (this.element.contains(e.relatedTarget)) return;
            clearTimeout(this.blurTimer);
            this.blurTimer = setTimeout(() => { if (!this.element.contains(document.activeElement)) this.close(); }, 150);
        };
        this.element.addEventListener('focusout', this.onFocusOut);
        // Перед отправкой формы набранное, но не выбранное не теряется (11.12.2026, VW 2610162184: вписали «Tayron X», нажали
        // «Сохранить», не тронув «Добавить «…»», — модель молча осталась пустой). На `window` в захвате — раньше остальных
        // слушателей формы (`save_bar`, `formCheck`), они увидят уже выбранное.
        this.onFormSubmit = (e) => this.guard(e);
        window.addEventListener('submit', this.onFormSubmit, true);
    }

    disconnect() {
        this.close();
        document.removeEventListener('click', this.onDocumentClick);
        this.element.removeEventListener('focusout', this.onFocusOut);
        window.removeEventListener('submit', this.onFormSubmit, true);
        this.later.cancel();
        clearTimeout(this.blurTimer);
    }

    search() {
        this.typed = true;
        this.unwarn();
        const had = this.hiddenTarget.value !== '';
        this.hiddenTarget.value = '';
        if (had) this.hiddenTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.later();
    }

    async load() {
        const q = this.inputTarget.value.trim();
        const url = new URL(this.urlValue, location.origin);
        url.searchParams.set('q', q);
        if (this.dependsValue) {
            const dep = this.near(this.dependsValue)?.value;
            if (!dep) { this.render([], q); return; }
            url.searchParams.set(this.paramValue, dep);
        }
        // Подсказки на каждую букву — без тоста; справочник не ответил — списка нет.
        const items = await getJson(url, { quiet: true });
        if (!Array.isArray(items)) { this.close(); return; }
        this.render(items, q);
    }

    render(items, q) {
        // Значения источников машины (`pinned`, 08.11.2026) — первыми, по совпадению с набранным; справочник — за ними без них.
        if (this.pinnedValue.length) {
            // Фильтр — только по набранному: при фокусе в поле стоит текущее значение, по нему варианты бы и пропали.
            const ql = this.typed ? q.toLowerCase() : '';
            const pins = this.pinnedValue.filter((p) => !ql || p.label.toLowerCase().includes(ql));
            const ids = new Set(pins.map((p) => String(p.id)));
            items = [...pins, ...items.filter((i) => !ids.has(String(i.id)))];
        }
        const exact = items.some((i) => i.label.toLowerCase() === q.toLowerCase());
        this.listTarget.innerHTML = '';
        for (const item of items) this.listTarget.append(this.option(item.label, item.hint, () => this.choose(item)));
        if (q && !exact && this.createValue) {
            this.listTarget.append(this.option(`Добавить «${q}»`, null, () => this.createNew(q), true));
        }
        if (this.listTarget.childElementCount) { this.show(); return; }
        // Совпадений нет, а поле ещё в руках (телефон, лист) — прячем только строки: лист остаётся во всю высоту, иначе он
        // схлопывался на каждой букве без совпадений и снова рос на следующей.
        if (this.picking && this.element.contains(document.activeElement)) { this.listTarget.hidden = true; return; }
        this.close();
    }

    option(label, hint, onPick, isCreate = false) {
        const b = document.createElement('button');
        b.type = 'button';
        // Длинная подсказка (район и регион у места) — строкой под названием; короткая (русское имя марки) — справа.
        b.className = 'combobox-option' + (isCreate ? ' combobox-create' : '') + (hint && hint.length > 16 ? ' combobox-option-stack' : '');
        // Подписи — данные (марка, имя, номер): текстом, не разметкой.
        const name = document.createElement('span');
        name.textContent = label;
        b.append(name);
        if (hint) {
            const sub = Object.assign(document.createElement('span'), { className: 'text-ink-muted text-sm', textContent: hint });
            b.append(sub);
        }
        b.addEventListener('click', onPick);
        return b;
    }

    choose(item) {
        this.typed = false;
        // Модель из источника другой марки — и марка её (без сброса модели: её ставим следом).
        if (item.brand) {
            const box = this.near('#cb-brand_id');
            const hidden = box?.querySelector('[name=brand_id]');
            if (hidden && hidden.value !== String(item.brand.id)) {
                hidden.value = item.brand.id;
                box.querySelector('.field-input').value = item.brand.label;
                hidden.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        this.inputTarget.value = item.label;
        this.hiddenTarget.value = item.id;
        this.close();
        this.hiddenTarget.dispatchEvent(new Event('change', { bubbles: true }));
        // Выбор целиком (подсказки ответа — плательщик ТС и прочее) — тем, кто рядом слушает.
        this.element.dispatchEvent(new CustomEvent('combobox:chosen', { detail: item, bubbles: true }));
        if (this.resetsValue) this.near(this.resetsValue)?.dispatchEvent(new CustomEvent('combobox:reset'));
    }

    async createNew(name) {
        if (this.busy) return;
        this.busy = true;
        try { await this.create(name); } finally { this.busy = false; }
    }

    async create(name) {
        const body = { name };
        if (this.dependsValue) body[this.paramValue] = this.near(this.dependsValue)?.value;
        const r = await post(this.createValue, body);
        const item = await r?.json().catch(() => null);
        if (item) this.choose(item);
    }

    // Вписано, а не выбрано: текст есть, значения нет, и вписанное само в форму не идёт (у `textName` идёт — там это и есть ответ).
    pending() {
        const input = this.inputTarget;
        return !input.name && !input.disabled && !this.hiddenTarget.disabled && input.value.trim() !== '' && this.hiddenTarget.value === '';
    }

    guard(event) {
        const form = this.hiddenTarget.form;
        if (!form || event.target !== form || this.settling || !this.pending()) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        this.settle(form, event.submitter);
    }

    // Ровно это название есть в справочнике — оно; нет, а создавать можно, — заводится, как «Добавить «…»»; иначе — ошибка под полем.
    async settle(form, submitter) {
        this.settling = true;
        try {
            const q = this.inputTarget.value.trim();
            const url = new URL(this.urlValue, location.origin);
            url.searchParams.set('q', q);
            const dep = this.dependsValue ? this.near(this.dependsValue)?.value : null;
            if (dep) url.searchParams.set(this.paramValue, dep);
            const items = !this.dependsValue || dep ? await getJson(url, { quiet: true }) : [];
            const same = Array.isArray(items) ? items.find((i) => String(i.label).trim().toLowerCase() === q.toLowerCase()) : null;
            if (same) this.choose(same);
            else if (this.createValue && (!this.dependsValue || dep)) await this.create(q);
            if (this.hiddenTarget.value === '') {
                this.warn(this.dependsValue && !dep ? 'Сначала выберите марку' : 'Выберите из списка');
                this.inputTarget.focus();
                return;
            }
            form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
        } finally {
            this.settling = false;
        }
    }

    warn(text) {
        this.element.classList.add('field-invalid');
        let note = this.element.querySelector(':scope > [data-combobox-error]');
        if (!note) {
            note = Object.assign(document.createElement('p'), { className: 'field-error' });
            note.dataset.comboboxError = '';
            this.element.append(note);
        }
        note.textContent = text;
    }

    unwarn() {
        const note = this.element.querySelector(':scope > [data-combobox-error]');
        if (!note) return;
        note.remove();
        this.element.classList.remove('field-invalid');
    }

    // Соседнее поле (марка у модели) — сначала в своей форме: на странице их бывает две (окно приёма парковки над
    // карточкой ТС), и document.querySelector брал марку чужой формы.
    near(selector) {
        return this.element.closest('form')?.querySelector(selector) ?? document.querySelector(selector);
    }

    open() {
        if (this.listTarget.childElementCount === 0) this.load();
        else this.show();
    }

    // Телефон (15.10.2026, владелец: «менеджера невозможно выбрать — список за клавиатурой, листаешь — едет всё окно»):
    // подсказки — строками прямо под полем, в потоке формы, как у «ТС» ссылки (car_field_controller). Они листаются
    // вместе со своим листом, а поле встаёт к его верху — строки ложатся над клавиатурой. Лист на это время постоянной
    // высоты (.sheet-picking), иначе он рос бы вверх с каждой строкой и уносил поле из-под пальца.
    // ПК — список в top layer (popover): поверх открытой шторки и любых overflow, под полем; места нет — над полем.
    inline() {
        return matchMedia('(hover: none) and (max-width: 1023.98px)').matches;
    }

    show() {
        const list = this.listTarget;
        if (this.inline() || !list.showPopover) {
            // Закрытый popover браузер не рисует вовсе (display: none) — в потоке формы список без него.
            if (list.hasAttribute('popover')) { if (list.matches(':popover-open')) list.hidePopover(); list.removeAttribute('popover'); }
            list.classList.add('is-inline');
            list.hidden = false;
            // Поле к верху листа — один раз, когда подсказки открылись, а не на каждую отрисовку: иначе лист дёргался
            // под пальцем с каждой буквой.
            if (this.picking) return;
            this.picking = true;
            this.sheet = this.element.closest('dialog.sheet');
            this.sheet?.classList.add('sheet-picking');
            requestAnimationFrame(() => this.lift());
            return;
        }
        list.hidden = false;
        if (!list.hasAttribute('popover')) list.setAttribute('popover', 'manual');
        this.place();
        if (!list.matches(':popover-open')) list.showPopover();
        this.onMove ??= () => this.place();
        addEventListener('scroll', this.onMove, { capture: true, passive: true });
        document.addEventListener('keyboard:change', this.onMove);
        addEventListener('resize', this.onMove);
    }

    // Поле — к верху своей прокрутки (лист, карточка строки), под липкую шапку листа: прокруткой листа, не страницы.
    lift() {
        const field = this.element;
        let box = field.parentElement;
        for (; box && box !== document.body; box = box.parentElement) {
            if (box.scrollHeight > box.clientHeight + 1 && /(auto|scroll)/.test(getComputedStyle(box).overflowY)) break;
        }
        if (!box || box === document.body) return;
        const bar = box.querySelector(':scope > .sheet-bar');
        const top = (bar ? bar.getBoundingClientRect().bottom : box.getBoundingClientRect().top) + 8;
        box.scrollTop += field.getBoundingClientRect().top - top;
    }

    // Координаты fixed-слоя — от всего экрана (layout viewport), видимая часть над клавиатурой — её низ из keyboard.js:
    // клавиатура iOS экран не ужимает.
    place() {
        const list = this.listTarget, r = this.inputTarget.getBoundingClientRect();
        const { bottom, height } = keyboard(), top = bottom - height;
        const below = bottom - r.bottom - 8;
        const max = Math.max(120, Math.min(260, below >= 160 ? below : r.top - top - 8));
        list.style.left = `${r.left}px`;
        list.style.width = `${r.width}px`;
        list.style.maxHeight = `${max}px`;
        if (below >= 160) { list.style.top = `${r.bottom + 4}px`; list.style.bottom = ''; }
        else { list.style.top = ''; list.style.bottom = `${innerHeight - r.top + 4}px`; }
    }

    close() {
        this.typed = false;
        const list = this.listTarget;
        list.hidden = true;
        list.classList.remove('is-inline');
        this.sheet?.classList.remove('sheet-picking');
        this.sheet = null;
        this.picking = false;
        if (list.matches?.(':popover-open')) list.hidePopover();
        if (this.onMove) {
            removeEventListener('scroll', this.onMove, { capture: true });
            document.removeEventListener('keyboard:change', this.onMove);
            removeEventListener('resize', this.onMove);
        }
    }

    // Марка сменилась — модель сбрасывается.
    reset() {
        this.inputTarget.value = '';
        this.hiddenTarget.value = '';
        this.listTarget.innerHTML = '';
    }
}
