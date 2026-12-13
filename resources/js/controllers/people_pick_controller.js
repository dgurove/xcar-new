import { Controller } from '@hotwired/stimulus';
import { closeSheet } from '../sheet';
import { copyText } from '../lib/clipboard';
import { csrf } from '../lib/http';
import { focusField } from '../keyboard';

// Выбор человека с созданием на месте (x-people.pick, 18.10.2026). Шторка: список строк с галкой и «+ Новый …»; новый —
// вторая панель той же шторки (выезд вбок, «‹» и её название в шапке, высота шторки постоянная). «Добавить» шлёт JSON на
// /people (без формы: шторка стоит и внутри чужих форм), ошибки — под полями, успех — в панели: данные входа или ссылка с
// «Отправить» и «Скопировать», а новый уже в списке и выбран. Выбор пишет скрытое поле формы; autosubmit — сразу
// отправляет форму. only — у шторки нет своего списка (кнопка «Добавить покупателя», строка в списке с галками): новый
// встаёт отмеченным в чужой список (`append` — селектор списка, имя галки — `name`) или страница перечитывается (`reload`).
export default class extends Controller {
    static targets = ['shown', 'hidden', 'list', 'panes', 'newPane', 'form', 'error', 'submit', 'done', 'doneTitle', 'doneSub', 'doneRows', 'passport', 'passportFiles',
        'shareBtn', 'copyBtn', 'finish', 'finishLabel', 'addRow', 'search'];
    static values = { kind: String, url: String, name: String, deal: Number, owner: Number, autosubmit: Boolean, placeholder: String, only: Boolean, append: String, reload: Boolean, away: String };

    connect() {
        // Системного листа нет (ПК) — «Отправить» прячется, «Скопировать» становится главной, как в `x-ui.share-link`.
        if (this.hasShareBtnTarget && !navigator.share) {
            this.shareBtnTarget.hidden = true;
            if (this.hasCopyBtnTarget) this.copyBtnTarget.classList.replace('btn-quiet', 'btn-accent');
        }
        this.dialog = this.element.querySelector('dialog');
        this.onClose = () => { this.clearSearch(); this.reset(); };
        this.dialog?.addEventListener('close', this.onClose);
        // Выбор строки ловит и само окно (13.12.2026, владелец: «выбрал, а куда нажимать» — галка стоит, окно висит; 08.12 с iPhone
        // то же, в эмуляции не повторяется): если `data-action` у строки не сработал, `change` всплывает сюда. Второй вызов `choose`
        // тем же выбором только закрывает окно.
        this.onPicked = (e) => {
            if (!(e.target instanceof HTMLInputElement) || e.target.type !== 'radio' || !e.target.name.startsWith('_pp_')) return;
            if (this.handled === e) return;
            queueMicrotask(() => { if (this.dialog?.open && this.handled !== e) this.choose(e); });
        };
        this.dialog?.addEventListener('change', this.onPicked);
        // Открыли шторку на ПК — курсор сразу в «Найти» (на телефоне — нет: выехала бы клавиатура поверх списка).
        if (this.dialog && this.hasSearchTarget) {
            this.watch = new MutationObserver(() => {
                if (this.dialog.open && matchMedia('(hover: hover)').matches) this.searchTarget.focus({ preventScroll: true });
            });
            this.watch.observe(this.dialog, { attributes: true, attributeFilter: ['open'] });
        }
    }

    disconnect() {
        this.dialog?.removeEventListener('close', this.onClose);
        this.dialog?.removeEventListener('change', this.onPicked);
        this.watch?.disconnect();
    }

    clearSearch() {
        if (!this.hasSearchTarget || !this.searchTarget.value) return;
        this.searchTarget.value = '';
        this.filter({ target: this.searchTarget });
    }

    // Строка списка выбрана: поле формы, подпись в строке-поле, событие соседям; autosubmit — форма уходит.
    // `away` — виды строк, что выбираются не здесь («В сделку»: покупатель с гаражом — только в гараж, 25.11.2026): поле не
    // меняется, событие `people:away` уводит выбор туда, где его можно сделать.
    choose(event) {
        this.handled = event;
        // Тот же выбор второй раз (щелчок и `change` одного нажатия — оба сюда): шторка только закрывается.
        if (this.hasHiddenTarget && event.target.checked && event.target.value === this.hiddenTarget.value && this.chosen === event.target) { this.leave(); return; }
        const option = event.target.closest('[data-people-option]');
        const name = option?.querySelector('[data-people-name]')?.textContent.trim() ?? '';
        const holder = option?.dataset.holder;
        if (holder && this.awayValue.split(' ').includes(holder)) {
            event.target.checked = false;
            const was = this.hasHiddenTarget && this.listTarget.querySelector(`input[type=radio][value="${CSS.escape(this.hiddenTarget.value)}"]`);
            if (was) was.checked = true;
            closeSheet(this.dialog);
            this.element.dispatchEvent(new CustomEvent('people:away', { bubbles: true, detail: { id: event.target.value, name, holder } }));
            return;
        }
        this.chosen = event.target;
        this.pick(event.target.value, name, option?.dataset.address, holder);
        this.leave();
    }

    // Нажатие на уже выбранного (03.12.2026, владелец со снимка iPhone: «Кому» в «Передать…» не закрывался, кнопки не видно):
    // `change` нет — выбор тот же, шторка просто закрывается. Новое значение закрывает `choose`.
    // 08.12.2026 (владелец с iPhone: «выбрал менеджера — непонятно, куда нажимать»; в эмуляции не повторилось): выбор и по
    // щелчку, не только по `change` — iOS мог отметить строку без `change`, и шторка оставалась с галкой.
    again(event) {
        if (!this.hasHiddenTarget || !event.target.checked) return;
        if (event.target.value !== this.hiddenTarget.value) { this.choose(event); return; }
        this.leave();
    }

    // Клавиатура поиска уходит до закрытия: иначе шторка под ней возвращается с размерами клавиатуры.
    // Не закрылась за анимацию (08.12.2026, iPhone: галка стоит, шторка висит) — закрываем без неё.
    leave() {
        if (this.dialog?.contains(document.activeElement)) document.activeElement.blur();
        const d = this.dialog;
        if (!d) return;
        closeSheet(d);
        clearTimeout(this.stuck);
        this.stuck = setTimeout(() => { if (d.open) { d.classList.remove('is-closing'); d.close(); } }, 600);
    }

    pick(id, name, address, holder) {
        if (!this.hasHiddenTarget) return;
        this.hiddenTarget.value = id;
        this.hiddenTarget.dispatchEvent(new Event('change', { bubbles: true }));
        const label = this.hasShownTarget ? this.shownTarget.querySelector('span') : null;
        if (label) {
            // «Себе» — выбор, а не пустое поле: его имя обычным текстом.
            const named = id || holder;
            label.textContent = named ? name : this.placeholderValue;
            label.className = named ? 'min-w-0 truncate' : 'text-accent-text';
        }
        this.element.dispatchEvent(new CustomEvent('people:picked', { bubbles: true, detail: { id, name, address, kind: this.kindValue, holder } }));
        if (this.autosubmitValue) this.hiddenTarget.form?.requestSubmit();
    }

    // Поиск — по словам, строчными и без «ё», как «Кому показывать» (`audience#filter`, 18.11.2026): «ива петр» находит «Иван
    // Петров». Группа без совпадений прячется целиком; ничего — «Никого не нашли».
    filter(event) {
        const words = event.target.value.toLowerCase().replaceAll('ё', 'е').split(/\s+/).filter(Boolean);
        let any = false;
        for (const row of this.listTarget.querySelectorAll('[data-people-option]')) {
            row.hidden = words.length > 0 && !words.every((w) => row.dataset.searchText.includes(w));
            any ||= !row.hidden;
        }
        for (const group of this.listTarget.querySelectorAll('[data-people-group]')) group.hidden = !group.querySelector('[data-people-option]:not([hidden])');
        const empty = this.listTarget.querySelector('[data-people-empty]');
        if (empty) empty.hidden = any || words.length === 0;
    }

    // Шапка шторки — как экран iOS: на второй панели «‹» и её название; в режиме only «‹» нет — назад некуда.
    bar(isNew) {
        const title = this.dialog?.querySelector('.sheet-bar h2');
        if (!title) return;
        this.title ??= title.textContent;
        title.textContent = isNew ? this.dialog.querySelector('.people-new-pane')?.dataset.newTitle ?? this.title : this.title;
        if (this.onlyValue) return;
        if (!this.backBtn) {
            this.backBtn = Object.assign(document.createElement('button'), { type: 'button', className: 'sheet-close -ml-2' });
            this.backBtn.setAttribute('aria-label', 'Назад');
            this.backBtn.innerHTML = '<svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>';
            this.backBtn.addEventListener('click', () => this.back());
            title.before(this.backBtn);
            title.classList.add('flex-1');
        }
        this.backBtn.hidden = !isNew;
    }

    add() {
        this.bar(true);
        if (!this.onlyValue) this.panesTarget.classList.add('is-new');
        const first = this.newPaneTarget.querySelector('[data-people-field]');
        if (first) setTimeout(() => focusField(first), 300);
    }

    back() {
        this.bar(false);
        this.panesTarget.classList.remove('is-new');
    }

    mode(event) {
        this.newPaneTarget.dataset.mode = event.target.value;
        this.clearErrors();
    }

    // Шторку закрыли — в следующий раз снова список и пустая форма.
    reset() {
        if (!this.hasPanesTarget) return;
        this.back();
        if (!this.hasFormTarget) return;
        this.formTarget.hidden = false;
        this.doneTarget.hidden = true;
        // Сегменты (доступ покупателя, что видит) — к выбору по умолчанию, поля — пустыми.
        this.formTarget.querySelectorAll('[data-people-field]').forEach((el) => {
            if (el.type === 'radio') el.checked = el.defaultChecked;
            else if (el.tagName === 'SELECT') el.selectedIndex = Math.max(0, [...el.options].findIndex((o) => o.defaultSelected));
            else {
                el.value = '';
                // Телефон чипами (`phones_controller`) перечитывает скрытое поле по change.
                if (el.type === 'hidden') el.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
        this.files = [];
        this.drawFiles();
        this.clearErrors();
        this.made = null;
    }

    clearErrors() {
        this.newPaneTarget.querySelectorAll('.field-invalid').forEach((f) => f.classList.remove('field-invalid'));
        this.newPaneTarget.querySelectorAll('.field-error[data-made]').forEach((e) => e.remove());
        this.errorTarget.classList.add('hidden');
    }

    async create() {
        if (this.busy) return;
        this.clearErrors();
        const link = this.newPaneTarget.dataset.mode === 'link';
        const person = {};
        if (!link) for (const el of this.newPaneTarget.querySelectorAll('[data-people-field]')) if (el.type !== 'radio' || el.checked) person[el.dataset.peopleField] = el.value;
        this.busy = true;
        this.submitTarget.classList.add('is-busy');
        let r;
        const payload = { kind: this.kindValue, mode: link ? 'link' : 'person', deal: this.dealValue || null, owner: this.ownerValue || null, _person: person };
        const files = link ? [] : (this.files || []);
        // С паспортом — файлами (FormData), без него — как было, JSON.
        let body = JSON.stringify(payload);
        const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' };
        if (files.length) {
            body = new FormData();
            for (const [k, v] of Object.entries(payload)) if (k !== '_person' && v !== null) body.append(k, v);
            for (const [k, v] of Object.entries(person)) body.append(`_person[${k}]`, v);
            for (const f of files) body.append('passport[]', f);
        } else headers['Content-Type'] = 'application/json';
        try {
            r = await fetch(this.urlValue, { method: 'POST', credentials: 'same-origin', headers, body });
        } catch {
            this.fail('Нет связи');
            return;
        } finally {
            this.busy = false;
            this.submitTarget.classList.remove('is-busy');
        }
        const data = await r.json().catch(() => null);
        if (r.status === 422 && data?.errors) { this.showErrors(data.errors); return; }
        if (!r.ok || !data) { this.fail('Не получилось'); return; }
        if (data.link) this.doneLink(data.link); else this.added(data);
    }

    // Паспорт к новому покупателю: файлы чипами с «×», уходят вместе с ним (`PeopleController::store`).
    passport(event) {
        this.files = [...(this.files || []), ...(event.target.files || [])].slice(0, 2);
        event.target.value = '';
        this.drawFiles();
    }

    dropFile(event) {
        this.files.splice(Number(event.currentTarget.dataset.index), 1);
        this.drawFiles();
    }

    drawFiles() {
        if (!this.hasPassportFilesTarget) return;
        const box = this.passportFilesTarget;
        box.innerHTML = '';
        (this.files || []).forEach((file, i) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'chip people-passport-file';
            chip.dataset.index = String(i);
            chip.dataset.action = 'people-pick#dropFile';
            chip.setAttribute('aria-label', `Убрать ${file.name}`);
            chip.innerHTML = '<span class="min-w-0 truncate"></span><span aria-hidden="true">×</span>';
            chip.firstChild.textContent = file.name;
            box.append(chip);
        });
        box.hidden = !(this.files || []).length;
    }

    fail(text) {
        this.errorTarget.textContent = text;
        this.errorTarget.classList.remove('hidden');
    }

    showErrors(errors) {
        let first = null;
        for (const [key, messages] of Object.entries(errors)) {
            const input = this.newPaneTarget.querySelector(`[data-people-field="${key}"]`);
            const field = input?.closest('.field');
            if (!field) { this.fail(messages[0]); continue; }
            field.classList.add('field-invalid');
            const p = Object.assign(document.createElement('p'), { className: 'field-error', textContent: messages[0] });
            p.dataset.made = '';
            field.append(p);
            first ??= input;
        }
        if (first) focusField(first);
    }

    // Новый человек: в свой список строкой (выбранным); данные входа — в панели, без них — сразу дальше.
    added(data) {
        this.made = data;
        if (!this.onlyValue) {
            const option = this.option(data.html, 'radio', this.listTarget.querySelector('input[type=radio]')?.name ?? `_pp_${this.nameValue}`);
            // «+ Новый …» стоит первой строкой (20.11.2026) — новый человек сразу под ней.
            if (this.hasAddRowTarget) this.addRowTarget.after(option); else this.listTarget.append(option);
            this.listTarget.querySelectorAll('input[type=radio]').forEach((i) => { i.checked = i === option.querySelector('input'); });
        }
        if (!data.credentials) { this.finish(); window.toast?.(data.toast || `${data.name} в списке`); return; }
        const c = data.credentials;
        // Текст — с сервера (`AddPerson::credentials`), одной копией с шторкой `x-users.credentials`.
        this.shareText = `${c.text}\n${c.url}`;
        this.doneTitleTarget.textContent = c.name;
        this.doneSubTarget.textContent = 'Данные для входа нужно отправить';
        this.rows([[c.via || 'Телефон', c.phone], ['Пароль', c.password], ['Вход', c.url.replace(/^https?:\/\//, '')]]);
        this.finishTarget.textContent = this.hasFinishLabelTarget ? this.finishLabelTarget.textContent : 'Готово';
        this.formTarget.hidden = true;
        this.doneTarget.hidden = false;
    }

    doneLink(link) {
        this.made = null;
        this.shareText = `${link.text}\n${link.url}`;
        this.doneTitleTarget.textContent = 'Ссылка готова';
        this.doneSubTarget.textContent = this.dealValue ? 'Придёт по ней — сам встанет покупателем этой сделки' : 'Одноразовая, действует неделю';
        this.rows([[null, link.url]]);
        this.finishTarget.textContent = 'Готово';
        this.formTarget.hidden = true;
        this.doneTarget.hidden = false;
    }

    rows(pairs) {
        this.doneRowsTarget.innerHTML = '';
        for (const [k, v] of pairs) {
            const row = document.createElement('div');
            row.className = 'row';
            if (k) {
                row.innerHTML = '<span class="shrink-0 text-ink-muted"></span><span class="min-w-0 flex-1 truncate text-right"></span>';
                row.children[0].textContent = k;
                row.children[1].textContent = v;
                if (k === 'Пароль') row.children[1].classList.add('font-mono', 'select-all');
            } else {
                row.innerHTML = '<span class="min-w-0 flex-1 break-all text-sm select-all"></span>';
                row.firstElementChild.textContent = v;
            }
            this.doneRowsTarget.append(row);
        }
    }

    option(html, type, name) {
        const holder = document.createElement('div');
        holder.innerHTML = html;
        const option = holder.firstElementChild;
        const input = option.querySelector('input');
        input.type = type;
        input.name = name;
        if (type === 'checkbox') input.removeAttribute('data-action');
        return option;
    }

    async share() {
        try { await navigator.share({ text: this.shareText }); } catch (e) { if (e?.name !== 'AbortError') this.copy(); }
    }

    copy() {
        copyText(this.shareText, 'В буфере');
    }

    // «Готово» / «Выбрать»: новый — в поле формы (форма уходит, если autosubmit), в чужой список отмеченным или
    // страница перечитывается; шторка закрывается.
    finish() {
        const made = this.made;
        this.made = null;
        closeSheet(this.dialog);
        if (!made) return;
        if (!this.onlyValue) { this.pick(String(made.id), made.name, made.address); return; }
        const list = this.appendValue ? document.querySelector(this.appendValue) : null;
        if (list) {
            const option = this.option(made.html, 'checkbox', this.nameValue);
            const input = option.querySelector('input');
            // Галка — как у соседних строк списка (счётчик «Открыть N», автосохранение группы).
            const twin = list.querySelector(`input[name="${CSS.escape(this.nameValue)}"]`);
            for (const a of twin?.attributes ?? []) if (a.name.startsWith('data-')) input.setAttribute(a.name, a.value);
            const row = twin?.closest('label');
            for (const a of row?.attributes ?? []) if (a.name.startsWith('data-select')) option.setAttribute(a.name, a.value);
            if (row) option.dataset.name = made.name.toLowerCase();
            input.checked = true;
            list.prepend(option);
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
        // Заведён с паспортом из «Покупателей» — сразу на его страницу: там скан читается и заполняет поля.
        if (made.go) window.Turbo?.visit(made.go);
        else if (this.reloadValue) window.Turbo?.visit(location.href, { action: 'replace' });
    }
}
