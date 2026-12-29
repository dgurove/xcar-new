// Проверка форм словами под полем, «Далее» по полям, ошибка — на экране.
import { focusField } from '../keyboard';

// Ошибка валидации приводит к полю: после морфа с preserve-scroll человек стоит у
// «Сохранить», а красное поле — вне экрана.
// Ошибка сервера бывает у x-ui.field (.field-invalid), у строки анкеты (.form-row.is-invalid) и голой подписью
// .field-error под своим полем — поле тогда ближайшее перед ней. Фрейм (кроме карточки строки — у неё своё) — так же.
const typed = 'input:not([type=hidden]), select, textarea';

function firstInvalid(root) {
    const bad = root.querySelector('.field-invalid .field-input, .form-row.is-invalid input, .form-row.is-invalid select');
    if (bad) return bad;
    // Скрытая подпись — место под ошибку, а не ошибка (диапазоны наценки, 08.11.2026: редактор партнёра на телефоне
    // открывался прокрученным к ним).
    const note = [...root.querySelectorAll('.field-error')].find((n) => !n.hidden && n.textContent.trim() !== '');
    for (let el = note?.previousElementSibling; el; el = el.previousElementSibling) {
        const field = el.matches(typed) ? el : el.querySelector(typed);
        if (field) return field;
    }
    return null;
}

export function focusInvalid() {
    // В шторке на телефоне — без фокуса: клавиатуры без нажатия нет, а поле в фокусе потом уже не ловит своё нажатие.
    const show = (root) => { const bad = firstInvalid(root); if (bad) focusField(bad, { keyboard: false }); };
    document.addEventListener('turbo:load', () => show(document));
    document.addEventListener('turbo:frame-load', (e) => { if (e.target.id !== 'detail') show(e.target); });
}

// Поля, что стоят внутри чужой формы, но не её данные (28.10.2026, разбор «Заполните поле» у письма): панель
// форматирования Trix (её диалог ссылки — `required` поле «Адрес»: открыли ссылку и спрятали панель «Aa» — пустое
// невидимое поле держало отправку письма, а `href` уходил вместе с письмом) и шторка выбора человека `x-people.pick`
// внутри формы вывоза, договора, исполнителя (`data-form-free`: её «+ Новый …» с почтой и телефоном собирает свои поля
// сам и шлёт JSON — неверная почта там держала форму-хозяина, а `_person[…]` уходили с ней мусором). Атрибут `form` на
// несуществующий id отвязывает поле от формы: форма его не проверяет и не отправляет, сам он работает как прежде.
// Новое такое место — `data-form-free` у обёртки, а не обход в проверке форм.
export function formFree() {
    const FREE = ':is(trix-toolbar, [data-form-free]) :is(input, select, textarea, button)';
    const detach = (el) => { if (!el.hasAttribute('form')) el.setAttribute('form', 'form-free'); };
    const free = (root) => {
        if (root.matches?.(FREE)) detach(root);
        root.querySelectorAll?.(FREE).forEach(detach);
    };
    free(document);
    // Trix строит панель уже после вставки редактора, шторки приходят потоками и фреймами.
    new MutationObserver((records) => {
        for (const r of records) for (const node of r.addedNodes) if (node.nodeType === 1) free(node);
    }).observe(document.documentElement, { childList: true, subtree: true });
}

// Своя проверка форм вместо пузыря Safari «Заполните это поле»: формам noValidate (при загрузке, новым из потоков и
// фреймов, при касании), на отправке — checkValidity(). Первое неверное поле получает фокус и ошибку словами там же,
// где её рисует сервер: в x-ui.field — .field-invalid и .field-error в конце поля, в строке .form-row — is-invalid и
// .form-row-error, у голого поля — строкой под ним (под рядом, если поле стоит в ряду с кнопкой). Текст — из
// data-check-text поля, иначе общий. Ввод снимает ошибку. novalidate в разметке и formnovalidate у кнопки — без проверки.
export function formCheck() {
    const own = (form) => form instanceof HTMLFormElement && 'check' in form.dataset;
    const mark = (form) => {
        if (!(form instanceof HTMLFormElement) || own(form) || form.hasAttribute('novalidate')) return;
        form.dataset.check = '';
        form.noValidate = true;
    };
    const markAll = (root) => root?.querySelectorAll?.('form').forEach(mark);
    markAll(document);
    document.addEventListener('turbo:load', () => markAll(document));
    new MutationObserver((records) => {
        for (const r of records) r.addedNodes.forEach((node) => {
            if (node.nodeType !== 1) return;
            if (node.tagName === 'FORM') mark(node);
            else if (node.firstElementChild) markAll(node);
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
    const touched = (event) => mark(event.target.closest?.('button, input, select, textarea')?.form ?? event.target.closest?.('form'));
    document.addEventListener('focusin', touched, true);
    document.addEventListener('pointerdown', touched, true);

    const signs = (n) => (n % 10 === 1 && n % 100 !== 11 ? 'знака' : 'знаков');
    const day = (value) => (/^\d{4}-\d{2}-\d{2}/.test(value) ? value.slice(0, 10).split('-').reverse().join('.') : value);
    const text = (el) => {
        const v = el.validity, dated = ['date', 'datetime-local', 'month', 'time'].includes(el.type);
        if (v.valueMissing) {
            if (el.dataset.checkText) return el.dataset.checkText;
            if (el.type === 'checkbox') return 'Нужна галка';
            if (el.type === 'radio' || el.tagName === 'SELECT') return 'Вариант не выбран';
            if (el.type === 'file') return 'Нужен файл';
            return 'Нужно заполнить';
        }
        if (v.typeMismatch) return el.type === 'email' ? 'Почта с ошибкой' : el.type === 'url' ? 'Ссылка с ошибкой' : 'Значение с ошибкой';
        if (v.tooShort) return `Не короче ${el.minLength} ${signs(el.minLength)}`;
        if (v.tooLong) return `Не длиннее ${el.maxLength} ${signs(el.maxLength)}`;
        if (v.rangeUnderflow) return `${dated ? 'Не раньше' : 'Не меньше'} ${day(el.min)}`;
        if (v.rangeOverflow) return `${dated ? 'Не позже' : 'Не больше'} ${day(el.max)}`;
        if (v.badInput) return dated ? 'Дата с ошибкой' : 'Нужно число';
        if (v.customError) return el.validationMessage;
        return el.title || 'Значение с ошибкой';
    };

    // Поле → как снять его ошибку.
    const shown = new Map();
    const clear = (el) => { shown.get(el)?.(); shown.delete(el); };
    const row = (node) => { const s = getComputedStyle(node); return s.display.includes('flex') && !s.flexDirection.startsWith('column'); };
    const show = (el) => {
        for (let d = el.closest('details:not([open])'); d; d = d.parentElement?.closest('details:not([open])')) d.open = true;
        const message = text(el);
        // Поле не видно — тостом, и с его названием: «Заполните поле» без него не говорило, какое.
        if (!el.getClientRects().length) {
            const name = el.labels?.[0]?.textContent?.trim() || el.getAttribute('aria-label') || el.placeholder || '';
            window.toast?.(name ? `${message}: ${name}` : message, 'danger');
            return;
        }
        const undo = [];
        const flag = (node, cls) => { if (node.classList.contains(cls)) return; node.classList.add(cls); undo.push(() => node.classList.remove(cls)); };
        const say = (box, selector, make) => {
            let note = box.querySelector(selector);
            if (note) { const was = note.textContent; undo.push(() => { note.textContent = was; }); }
            else { note = make(); box.append(note); undo.push(() => note.remove()); }
            note.textContent = message;
        };
        const box = el.closest('.field, .form-row');
        if (box?.matches('.form-row')) {
            flag(box, 'is-invalid');
            say(box, '.form-row-error', () => Object.assign(document.createElement('span'), { className: 'form-row-error' }));
        } else if (box) {
            flag(box, 'field-invalid');
            say(box, ':scope > .field-error', () => Object.assign(document.createElement('p'), { className: 'field-error' }));
        } else {
            // Голое поле: под ним, галка — под своей подписью, переключатели — под всей группой, поле в ряду — под рядом
            // (форма-ряд «поле и кнопка» — под формой).
            let anchor = ['checkbox', 'radio'].includes(el.type) ? el.closest('label') ?? el : el;
            if (el.type === 'radio' && el.name) {
                const group = [...document.getElementsByName(el.name)].filter((r) => r.form === el.form);
                while (anchor.parentElement && !group.every((r) => anchor.contains(r))) anchor = anchor.parentElement;
            }
            while (anchor !== el.form && anchor.parentElement && row(anchor.parentElement)) anchor = anchor.parentElement;
            const note = Object.assign(document.createElement('p'), { className: 'field-error', textContent: message });
            // Под подписью галки или рядом — с их отступом слева, как серверная ошибка.
            if (anchor !== el) note.style.paddingInlineStart = getComputedStyle(anchor).paddingInlineStart;
            anchor.after(note);
            // Вплотную к полю, как серверная ошибка (6 px), каким бы ни был зазор между строками формы.
            const parent = getComputedStyle(anchor.parentElement);
            const gap = /flex|grid/.test(parent.display) ? parseFloat(parent.rowGap) || 0 : 0;
            const below = parseFloat(getComputedStyle(anchor).marginBottom) || 0;
            note.style.marginTop = `${6 - gap - below}px`;
            // Отступ поля снизу (mb-3 у заметки) переходит к ошибке: следующая строка не прилипает к ней.
            if (below) note.style.marginBottom = `${below}px`;
            undo.push(() => note.remove());
        }
        el.setAttribute('aria-invalid', 'true');
        undo.push(() => el.removeAttribute('aria-invalid'));
        shown.set(el, () => undo.forEach((fn) => fn()));
        focusField(el);
    };

    // Раньше Turbo и обработчиков формы: неверная форма не отправляется вовсе, как с проверкой браузера.
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!own(form) || event.submitter?.formNoValidate) return;
        for (const el of [...shown.keys()]) if (el.form === form || !el.isConnected) clear(el);
        // Чужие поля внутри формы (панель Trix, «+ Новый …») к ней не относятся вовсе — `formFree`.
        const bad = [...form.elements].find((el) => el.willValidate && !el.validity.valid);
        if (!bad) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        show(bad);
    }, true);
    const fix = (event) => {
        const el = event.target;
        if (shown.has(el)) clear(el);
        else if (el.type === 'radio') for (const k of [...shown.keys()]) if (k.name === el.name && k.form === el.form) clear(k);
    };
    document.addEventListener('input', fix, true);
    document.addEventListener('change', fix, true);
}

// Enter в поле с enterkeyhint="next" из разметки (логин) переводит к следующему пустому полю формы (паролю), а не
// отправляет её; следующее заполнено (пароль подставил менеджер паролей) — отправляет. У форм с next_controller свои правила.
export function enterNext() {
    const SKIP = ['hidden', 'checkbox', 'radio', 'submit', 'button', 'file', 'image', 'reset'];
    document.addEventListener('keydown', (event) => {
        const el = event.target;
        if (event.key !== 'Enter' || event.defaultPrevented || event.isComposing || el.tagName !== 'INPUT' || el.getAttribute('enterkeyhint') !== 'next') return;
        const form = el.form;
        if (!form || form.matches('[data-controller~="next"]')) return;
        const fields = [...form.elements];
        const next = fields.slice(fields.indexOf(el) + 1).find((f) => f.matches('input, select, textarea') && !SKIP.includes(f.type) && !f.disabled && f.getClientRects().length);
        if (!next || next.value !== '') return;
        event.preventDefault();
        focusField(next);
    });
}
