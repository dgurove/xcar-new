import { Controller } from '@hotwired/stimulus';
import { shrink } from '../../lib/image.js';
import { request } from '../../lib/http.js';
import { closeSheet, openSheet } from '../../sheet.js';
import * as Turbo from '@hotwired/turbo';
import { icon } from '../../lib/icon';

// «Приложить» одним документом (`x-ui.photo-pdf`; 06.11.2026 парковка, 24.11.2026 сделка): кнопка — выбор файлов, телефон
// показывает своё меню (медиатека, камера, файлы); выбрали — шторка: плитками по порядку, «×» убирает, «‹» ставит раньше,
// «+» — ещё; название (подсказки чипами) обязательно. «Сохранить» ужимает фото в телефоне (страница — 2000 px: мелкий текст
// читается), PDF и Word шлёт как есть — одним запросом; сервер собирает один документ (`PhotosPdf::document`). Word — только
// один и без фото (иначе слово в шторке). Готово — событие `photo-pdf:saved` с ответом ({id|html, name, pages}), `html`
// (строка вложения письма) встаёт в `append`, `reload` — страница перечитывается (сделка: тост пришёл с сервера).
// `split` — можно «Отдельными файлами»: каждый файл своим документом и своим названием (запросы по очереди).
export default class extends Controller {
    static targets = ['pages', 'name', 'save', 'error', 'bar', 'more', 'modes', 'one', 'with'];
    static values = { url: String, kind: String, stage: String, vehicle: String, append: String, name: String, word: Boolean, fields: Object, split: Boolean };

    connect() {
        this.files = [];
        // «Отдельными файлами» (01.12.2026, Лиза: «прикрепляю договор и акт — всё объединяется в один PDF, неудобно»): каждый
        // файл — своим документом со своим названием, тем же адресом по очереди.
        this.many = false;
    }

    disconnect() {
        this.files.forEach((f) => f.url && URL.revokeObjectURL(f.url));
    }

    add(e) {
        const picked = [...e.target.files].map((file) => ({ file, kind: kindOf(file) })).filter((f) => f.kind && (f.kind !== 'word' || this.wordValue));
        e.target.value = '';
        // Адрес в памяти — и у PDF: плитка открывает выбранный файл шторкой документов до «Сохранить» (05.12.2026, менеджеры: «не
        // можем посмотреть, то ли прикрепилось»). Word шторка рисует через сервер — ему адреса нет.
        picked.forEach((f) => this.files.push({ ...f, url: f.kind !== 'word' ? URL.createObjectURL(f.file) : null, title: null }));
        this.errorTarget.hidden = true;
        this.render();
        const dialog = this.element.querySelector('dialog');
        if (picked.length && dialog && !dialog.open) openSheet(dialog);
    }

    remove(e) {
        const i = Number(e.params.index);
        if (this.files[i].url) URL.revokeObjectURL(this.files[i].url);
        this.files.splice(i, 1);
        this.render();
    }

    earlier(e) {
        const i = Number(e.params.index);
        if (i > 0) [this.files[i - 1], this.files[i]] = [this.files[i], this.files[i - 1]];
        this.render();
    }

    mode(e) {
        this.many = e.target.value === 'many';
        this.errorTarget.hidden = true;
        this.render();
    }

    // Чип названия: одним файлом — в поле названия, отдельными — в поле, где курсор (иначе в первое пустое).
    pick(e) {
        if (this.many) {
            const field = this.pagesTarget.contains(this.lastTitle) ? this.lastTitle : this.pagesTarget.querySelector('input[data-index]:placeholder-shown') ?? this.pagesTarget.querySelector('input[data-index]');
            if (field) {
                field.value = e.params.name;
                this.files[Number(field.dataset.index)].title = field.value;
            }
        } else {
            this.nameTarget.value = e.params.name;
            this.nameTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
        this.errorTarget.hidden = true;
    }

    title(e) {
        this.lastTitle = e.target;
        this.files[Number(e.target.dataset.index)].title = e.target.value;
    }

    // Название файла отдельно: своё вписанное, иначе имя файла без расширения; у фото — общее название с номером.
    defaultTitle(f, i) {
        if (f.kind !== 'image') return f.file.name.replace(/\.[^.]+$/, '').replace(/[_]+/g, ' ').trim();
        const base = this.nameTarget.value.trim();
        return base ? `${base} ${i + 1}` : '';
    }

    render() {
        const box = this.pagesTarget;
        const n = this.files.length;
        const splittable = this.splitValue && n > 1;
        if (!splittable) this.many = false;
        if (this.hasModesTarget) {
            this.modesTarget.hidden = !splittable;
            const radio = this.modesTarget.querySelector(`input[value="${this.many ? 'many' : 'one'}"]`);
            if (radio) radio.checked = true;
        }
        if (this.hasOneTarget) this.oneTarget.hidden = this.many;
        box.classList.toggle('photo-pdf-rows', this.many);
        box.classList.toggle('report-shots', !this.many);
        box.replaceChildren();
        this.files.forEach(({ url, file, kind }, i) => {
            const tile = document.createElement('div');
            if (this.many) {
                tile.className = 'photo-pdf-row';
                tile.innerHTML = `<span class="photo-pdf-thumb">${kind === 'image' ? '<img alt="">' : `<span class="photo-pdf-ext photo-pdf-ext--${kind}"></span>`}${url ? OPEN : ''}</span>`
                    + `<input type="text" class="field-input" autocomplete="off" placeholder="Название" data-index="${i}" data-action="input->photo-pdf#title focus->photo-pdf#title">`
                    + `<button type="button" class="photo-pdf-row-x" aria-label="Убрать" data-action="photo-pdf#remove" data-photo-pdf-index-param="${i}">${icon('close', 'size-4')}</button>`;
                const input = tile.querySelector('input');
                input.value = this.files[i].title ?? this.defaultTitle(this.files[i], i);
                this.files[i].title = input.value;
            } else {
                tile.className = 'report-shot photo-pdf-page' + (kind === 'image' ? '' : ' photo-pdf-file');
                tile.innerHTML = (kind === 'image' ? '<img alt="">' : `<span class="photo-pdf-ext photo-pdf-ext--${kind}"></span><span class="photo-pdf-fname"></span>`)
                    + (url ? OPEN : '')
                    + `<span class="photo-pdf-n nums">${i + 1}</span>`
                    + `<button type="button" class="photo-pdf-x" aria-label="Убрать" data-action="photo-pdf#remove" data-photo-pdf-index-param="${i}">${icon('close', 'size-3.5', 'bold')}</button>`
                    + (i ? `<button type="button" class="photo-pdf-up" aria-label="Раньше" data-action="photo-pdf#earlier" data-photo-pdf-index-param="${i}">${icon('back', 'size-3.5')}</button>` : '');
                if (kind !== 'image') tile.querySelector('.photo-pdf-fname').textContent = file.name;
            }
            if (url) {
                const open = tile.querySelector('.photo-pdf-open');
                Object.assign(open, { href: url, title: file.name });
                Object.assign(open.dataset, { doc: kind, docName: file.name.replace(/\.[^.]+$/, '') });
            }
            if (kind === 'image') tile.querySelector('img').src = url;
            else tile.querySelector('.photo-pdf-ext').textContent = (file.name.split('.').pop() || kind).toUpperCase();
            box.append(tile);
        });
        if (this.hasMoreTarget && !this.many) box.append(this.moreTarget.content.cloneNode(true));
        // Отдельными — «+ Ещё файл» строкой под файлами: тот же выбор.
        if (this.many) {
            const more = document.createElement('label');
            more.className = 'photo-pdf-add';
            more.innerHTML = '<span class="photo-pdf-thumb">' + icon('add', 'size-7') + '</span><span>Ещё файл</span><input type="file" multiple class="sr-only" data-action="change->photo-pdf#add">';
            more.querySelector('input').accept = this.element.querySelector('input[type=file]')?.accept ?? '';
            box.append(more);
        }
        const images = this.files.filter((f) => f.kind === 'image').length;
        const word = this.files.some((f) => f.kind === 'word');
        const mixed = word && n > 1 && !this.many;
        if (mixed) this.fail('Word не объединить с другими файлами: нужно выбрать «Отдельными файлами» или убрать его');
        else if (this.errorTarget.textContent.startsWith('Word')) this.errorTarget.hidden = true;
        this.saveTarget.disabled = !n || mixed;
        this.saveTarget.textContent = this.many ? `Сохранить ${n} ${plural(n, 'документ', 'документа', 'документов')}`
            : n === 1 && !images ? 'Сохранить'
            : images === n && n ? `Сохранить PDF, ${n} ${plural(n, 'страница', 'страницы', 'страниц')}` : 'Сохранить PDF';
    }

    // Один документ: файлы по порядку и название — одним запросом.
    async send(files, name, from, to) {
        const form = new FormData();
        for (const [i, { file, kind }] of files.entries()) {
            const page = kind === 'image' ? await shrink(file, { max: 2000, quality: 0.85 }) : file;
            form.append('pages[]', page, page.name || `page-${i + 1}.jpg`);
            this.progress(from + (to - from) * 0.6 * (i + 1) / files.length);
        }
        for (const [k, v] of Object.entries(this.fieldsValue)) form.append(k, v);
        // Поля места вызова (слот `with`: сумма оплаты).
        if (this.hasWithTarget) this.withTarget.querySelectorAll('input[name]').forEach((f) => form.append(f.name, f.value));
        form.append('name', name);
        if (this.kindValue) form.append('kind', this.kindValue);
        if (this.stageValue) form.append('stage', this.stageValue);
        if (this.vehicleValue) form.append('vehicle', this.vehicleValue);
        // Отказ сервера — своими словами, «Нет связи» — только когда ответа нет вовсе (25.11.2026: 404 читался как обрыв).
        const r = await request(this.urlValue, { method: 'POST', body: form, quiet: true, statuses: [403, 404, 413, 419, 422, 500, 502, 503, 504], timeout: 120000 });
        const answer = r ? await r.json().catch(() => ({})) : null;
        if (!r) throw new Error('Нет связи');
        if (!r.ok) throw new Error(refusal(r.status, answer));
        this.progress(to);

        return answer;
    }

    async save() {
        const name = this.nameTarget.value.trim();
        if (!this.files.length || this.busy) return;
        if (this.many) {
            const empty = this.files.findIndex((f) => !(f.title ?? '').trim());
            if (empty >= 0) {
                this.fail('Как назвать документ?');
                this.pagesTarget.querySelector(`input[data-index="${empty}"]`)?.focus();
                return;
            }
        } else if (!name) return this.fail('Как назвать документ?', true);
        this.busy = true;
        this.saveTarget.disabled = true;
        this.errorTarget.hidden = true;
        this.progress(0.05);
        let done = 0;
        try {
            const answers = [];
            if (this.many) {
                const n = this.files.length;
                for (const [i, f] of this.files.entries()) {
                    answers.push(await this.send([f], f.title.trim(), 0.05 + 0.95 * i / n, 0.05 + 0.95 * (i + 1) / n));
                    done++;
                }
            } else {
                answers.push(await this.send(this.files, name, 0.05, 1));
                done = 1;
            }
            this.finish(answers);
        } catch (err) {
            // Отдельными: ушедшие убираем из шторки, чтобы «Сохранить» не прислал их второй раз.
            if (this.many && done) {
                this.files.splice(0, done).forEach((f) => f.url && URL.revokeObjectURL(f.url));
                this.render();
            }
            this.fail(err.message || 'PDF не сформировался');
        } finally {
            this.busy = false;
            this.progress(null);
            this.saveTarget.disabled = !this.files.length;
        }
    }

    finish(answers) {
        const last = answers[answers.length - 1] ?? {};
        // Сделка: файл лёг в договор или шаг, шаг мог пройти — страница целиком заново, тост — с сервера.
        if (answers.some((a) => a.reload)) {
            answers.forEach((a) => this.element.dispatchEvent(new CustomEvent('photo-pdf:saved', { bubbles: true, detail: a })));
            this.reset();
            const open = this.element.querySelector('dialog');
            if (open?.open) closeSheet(open);
            Turbo.visit(location.href, { action: 'replace' });
            return;
        }
        for (const answer of answers) {
            if (answer.html && this.appendValue) document.querySelector(this.appendValue)?.insertAdjacentHTML('beforeend', answer.html);
            // Файлы шага окна приёма и выдачи — список бумаг заново потоком (`park.vehicles.papers-stream`).
            if (answer.stream) Turbo.renderStreamMessage(answer.stream);
            this.element.dispatchEvent(new CustomEvent('photo-pdf:saved', { bubbles: true, detail: answer }));
        }
        window.toast?.(answers.length > 1 ? `Сохранено ${answers.length} ${plural(answers.length, 'документ', 'документа', 'документов')}`
            : last.pages ? `${last.name}, ${last.pages} ${plural(last.pages, 'страница', 'страницы', 'страниц')}` : last.name);
        this.reset();
        const dialog = this.element.querySelector('dialog');
        if (dialog?.open) closeSheet(dialog);
    }

    reset() {
        this.files.forEach((f) => f.url && URL.revokeObjectURL(f.url));
        this.files = [];
        this.many = false;
        this.nameTarget.value = this.nameValue;
        this.nameTarget.defaultValue = this.nameValue;
        this.render();
    }

    fail(text, field = false) {
        this.errorTarget.textContent = text;
        this.errorTarget.hidden = false;
        if (field) (window.focusField ?? ((el) => el.focus()))(this.nameTarget);
    }

    progress(p) {
        if (!this.hasBarTarget) return;
        this.barTarget.hidden = p === null;
        if (p !== null) this.barTarget.style.setProperty('--p', String(p));
    }
}

function plural(n, one, few, many) {
    const m10 = n % 10, m100 = n % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return few;
    return many;
}

// Почему сервер не принял: ошибка поля и своё слово сервера — как есть (422), остальное — по коду.
function refusal(status, answer) {
    if (status === 422) return answer?.errors?.name?.[0] || Object.values(answer?.errors ?? {})[0]?.[0] || answer?.message || 'PDF не сформировался';
    if (status === 413) return 'Файлы слишком большие';
    if (status === 403 || status === 404 || status === 419) return 'Сюда приложить нельзя, нужно обновить страницу';
    return 'PDF не сформировался, можно повторить';
}

// Фото (и HEIC без типа), PDF, Word; остальное не берём.
// Слой плитки, что открывает выбранный файл шторкой документов (`docs_controller` ловит `a[data-doc]`, в модальной шторке — поверх неё,
// вкладками — все выбранные); «×», «‹» и номер лежат над ним.
const OPEN = '<a class="photo-pdf-open" aria-label="Посмотреть"></a>';

function kindOf(file) {
    if (file.type.startsWith('image/') || /\.(heic|heif)$/i.test(file.name)) return 'image';
    if (file.type === 'application/pdf' || /\.pdf$/i.test(file.name)) return 'pdf';
    if (/\.docx?$/i.test(file.name)) return 'word';
    return null;
}
