import { Controller } from '@hotwired/stimulus';
import { icon } from '../../lib/icon';

// Телефоны чипами — одна дверь ввода номера на всё приложение (02.12.2026, владелец: «несколько телефонов, как адресаты почты
// чипами: ввёл — новый, быстро удалять и править; ввод номеров везде к единому красивому модулю»). Устроен как адресаты
// письма (`recipients_controller`): поле формы — скрытое `name`, номера через запятую видом «+7 916 123-45-67» (сервер
// разбирает `Phone::normalize` / `Phone::list`), чипы рисуются отсюда.
// Набрали полный номер РФ — он сам становится чипом, можно сразу набирать следующий (пробелы, скобки, дефисы внутри номера
// не мешают); запятая, «;», «/», Enter и уход с поля — чипом что набрано (иностранный, с добавочным — как есть). Вставка с
// несколькими номерами — несколько чипов. Нажатие по чипу — снова текстом, × — убрать, Backspace в пустом поле — последний
// в текст. max — сколько номеров (по умолчанию один: тогда после чипа поле ввода прячется).

const digitsOf = (s) => s.replace(/\D+/g, '');

// «8 (916) 123-45-67», «+7 916…», «916…» → «79161234567»; не номер РФ → null. Как `Phone::normalize`.
export const normalize = (raw) => {
    if (/^\s*\+(?!7)/.test(raw)) return null;
    let d = digitsOf(raw);
    if (d.length === 10) d = '7' + d;
    else if (d.length === 11 && d[0] === '8') d = '7' + d.slice(1);
    return /^7\d{10}$/.test(d) ? d : null;
};

export const format = (d) => `+7 ${d.slice(1, 4)} ${d.slice(4, 7)}-${d.slice(7, 9)}-${d.slice(9, 11)}`;

// Набранное уже полный номер РФ — дальше пойдёт следующий.
const complete = (raw) => {
    if (/^\s*\+(?!7)/.test(raw)) return false;
    const d = digitsOf(raw);
    return (d[0] === '9' && d.length >= 10) || ((d[0] === '7' || d[0] === '8') && d.length >= 11);
};

const shown = (raw) => {
    const n = normalize(raw);
    return n ? format(n) : raw.trim().replace(/\s+/g, ' ');
};

// Номер похож на телефон: от 5 до 15 цифр (иностранный, короткий городской с добавочным — как есть).
const sane = (text) => normalize(text) !== null || (digitsOf(text).length >= 5 && digitsOf(text).length <= 15);

// Текст → готовые номера и недописанный хвост. final — хвост тоже номером (Enter, уход с поля, вставка).
const split = (text, final) => {
    const out = [];
    let buf = '';
    const flush = () => { if (/\d/.test(buf)) out.push(shown(buf)); buf = ''; };
    for (const ch of text) {
        if (/[,;/\n]/.test(ch)) { flush(); continue; }
        if (ch === ' ' && buf.trim() === '') continue;
        buf += ch;
        if (complete(buf)) flush();
    }
    if (final) { flush(); return { done: out, rest: '' }; }
    return { done: out, rest: buf.replace(/^\s+/, '') };
};

export default class extends Controller {
    static targets = ['value', 'input', 'list'];
    static values = { max: { type: Number, default: 1 } };

    connect() {
        this.load();
        this.form = this.valueTarget.form;
        // Отправка: недописанный номер — чипом; без номера при обязательном или с неверным — ошибка у поля.
        // Только своей формы — той, к которой поле относится сейчас (09.12.2026, «Назначить вывоз» молчал: телефон «+ Новый
        // логист» стоит внутри формы вывоза, отвязан от неё `formFree`; после морфа страницы контроллер подключился раньше
        // отвязки, взял форму вывоза и держал её пустым обязательным номером, ошибка — в невидимом поле).
        this.onSubmit = (e) => {
            if (!this.element.isConnected || this.valueTarget.form !== e.target) return;
            this.commit(true);
            const bad = this.list.find((p) => !sane(p));
            const error = this.overflow
                ? `Не больше ${this.maxValue === 2 ? 'двух номеров' : this.maxValue + ' номеров'}`
                : bad ? `Номер с ошибкой: ${bad}`
                : (this.valueTarget.dataset.required !== undefined && !this.list.length ? 'Нужен номер телефона' : null);
            this.showError(error);
            if (error) { e.preventDefault(); e.stopImmediatePropagation(); this.inputTarget.hidden = false; this.inputTarget.focus(); }
        };
        this.form?.addEventListener('submit', this.onSubmit, true);
    }

    disconnect() {
        this.form?.removeEventListener('submit', this.onSubmit, true);
    }

    // Значение поля → чипы (первый показ, old(), заполнение из скана — `fill.js` шлёт change).
    load() {
        if (this.syncing) return;
        this.list = [];
        this.overflow = false;
        this.add(split(this.valueTarget.value, true).done);
        this.render();
    }

    add(items) {
        for (const p of items) {
            const key = normalize(p) || p;
            if (this.list.some((x) => (normalize(x) || x) === key)) continue;
            if (this.list.length >= this.maxValue) { this.overflow = true; continue; }
            // Поправленный чип встаёт на своё место, а не в конец.
            if (this.editAt != null) { this.list.splice(Math.min(this.editAt, this.list.length), 0, p); this.editAt = null; }
            else this.list.push(p);
        }
    }

    sync() {
        const value = this.list.join(', ');
        if (this.valueTarget.value === value) return;
        this.valueTarget.value = value;
        this.syncing = true;
        this.valueTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.valueTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.syncing = false;
    }

    render() {
        this.listTarget.replaceChildren(...this.list.map((p, i) => {
            const chip = document.createElement('span');
            chip.className = 'phone-chip' + (sane(p) ? '' : ' is-bad');
            const label = document.createElement('button');
            label.type = 'button';
            label.className = 'phone-chip-label nums';
            label.textContent = p;
            label.addEventListener('click', (e) => { e.stopPropagation(); this.edit(i); });
            const x = document.createElement('button');
            x.type = 'button';
            x.className = 'phone-chip-x';
            x.setAttribute('aria-label', 'Убрать');
            x.innerHTML = icon('remove', 'size-3.5');
            x.addEventListener('click', (e) => { e.stopPropagation(); this.remove(i); });
            chip.append(label, x);
            return chip;
        }));
        const full = this.list.length >= this.maxValue;
        // Полон и в поле пусто — поле ввода прячется (один номер: только чип); правка — нажатием по чипу.
        this.inputTarget.hidden = full && this.inputTarget.value === '';
        this.element.classList.toggle('has-phones', this.list.length > 0);
        // С номерами подсказка — пробел: по `:placeholder-shown` пустой ввод схлопывается (CSS).
        this.inputTarget.placeholder = this.list.length ? ' ' : (this.inputTarget.dataset.placeholder || '');
    }

    remove(i) {
        this.list.splice(i, 1);
        this.overflow = false;
        this.showError(null);
        this.render();
        this.sync();
        this.inputTarget.focus();
    }

    // Нажатие по пустому месту поля — курсор в ввод.
    focus(e) {
        if (e.target.closest('.phone-chip')) return;
        if (this.inputTarget.hidden) return;
        this.inputTarget.focus();
    }

    // Набранное → чипы. final — и недописанный хвост.
    commit(final = false) {
        const { done, rest } = split(this.inputTarget.value, final);
        const before = this.list.length;
        this.add(done);
        this.inputTarget.value = rest;
        if (this.list.length !== before || final) { this.render(); this.sync(); }
        if (this.overflow) this.showError(`Не больше ${this.maxValue === 2 ? 'двух номеров' : this.maxValue + ' номеров'}`);
    }

    typed() {
        const text = this.inputTarget.value;
        if (/[,;/\n]/.test(text) || complete(text)) this.commit();
        this.showError(null);
    }

    key(e) {
        if (e.key === 'Enter') {
            // Enter с набранным — чип; пустой Enter — как обычно (отправка формы).
            if (this.inputTarget.value.trim()) { e.preventDefault(); this.commit(true); }
            return;
        }
        if ((e.key === ',' || e.key === ';') && this.inputTarget.value.trim()) {
            e.preventDefault();
            this.commit(true);
            return;
        }
        if (e.key === 'Backspace' && this.inputTarget.value === '' && this.list.length) {
            e.preventDefault();
            this.edit(this.list.length - 1);
        }
    }

    paste(e) {
        const text = e.clipboardData?.getData('text') ?? '';
        if (!text.trim()) return;
        e.preventDefault();
        this.inputTarget.value += text;
        this.commit(true);
    }

    // Уход с поля — сразу чипом (формы, что шлёт скрипт — «+ Новый покупатель», — читают значение по нажатию кнопки);
    // нажатие по чипу или × внутри поля — не уход.
    blur(e) {
        if (e.relatedTarget && this.element.contains(e.relatedTarget)) return;
        this.commit(true);
    }

    // Чип обратно в текст — поправить.
    edit(i) {
        this.commit(true);
        const [p] = this.list.splice(i, 1);
        if (p === undefined) return;
        this.editAt = i;
        this.overflow = false;
        this.inputTarget.value = p;
        this.render();
        this.sync();
        this.inputTarget.hidden = false;
        this.inputTarget.focus();
        this.inputTarget.setSelectionRange(p.length, p.length);
    }

    showError(text) {
        const box = this.element.parentElement?.querySelector(':scope > [data-phones-error]');
        if (!box) return;
        box.textContent = text || '';
        box.hidden = !text;
        this.element.closest('.field')?.classList.toggle('field-invalid', !!text);
    }
}
