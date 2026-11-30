import { Controller } from '@hotwired/stimulus';
import { filler } from '../fill.js';
import { getJson, request } from '../lib/http';

// Карточка организации файлами (x-billing.card-files, 27.11.2026): выбранные файлы уходят на сервер сразу, ответ — тот же блок
// заново (строки файлов), он встаёт на место. Пока файлы есть, поля ИП и организации в этой форме не обязательны: снимаем
// `required` (formCheck их пропускает), сервер не просит их же (`PartyRules::passport(files:)`). Удалили последний — поля снова
// обязательны.
// Распознавание (30.11.2026, как у паспорта): после загрузки сервер читает все файлы (`ReadCard`), блок опрашивает `live` раз в
// 2 с и ставит прочитанное в поля с подсветкой: сверенное (ключ, ЕГРЮЛ, справочник БИК) — поверх, прочее — в пустые;
// «Распознать заново» и поворот фото — всё поверх. Реестр поправил документ — «в документе: …» красным под полем. ИНН ИП при
// выбранной организации (и наоборот) — вид переключается сам, если его можно менять.
// Видимое включённое поле этого имени: у ИП и организации одноимённые, скрытая группа до переключения не выключена.
const live = (root, name) => [...root.querySelectorAll(`[name="${name}"]`)].find((el) => !el.disabled && !el.closest('[hidden]'));
const KEYS = { name: 'name', inn: 'inn', kpp: 'kpp', ogrn: 'ogrn', legal_address: 'legal_address', director: 'director', bank_name: 'bank_name', bik: 'bik', account: 'account', corr_account: 'corr_account' };
const FIELDS = ['name', 'org', 'inn', 'ogrn', 'legal_address', 'director', 'bank_name', 'bik', 'account'];

export default class extends Controller {
    static values = { url: String, key: String, count: Number, reading: Boolean };

    static targets = ['hint', 'error', 'row', 'reread', 'text'];

    connect() {
        this.relax(this.countValue > 0);
        this.onPaneRotate = (e) => this.turn(e.detail.id);
        this.element.addEventListener('card-files:rotate', this.onPaneRotate);
        if (this.readingValue) this.poll();
        // Прочитано раньше, а поля пустые (закрыли шторку до конца чтения) — подставить сразу, в пустые.
        else if (this.rowTargets.some((r) => r.dataset.state === 'done')) getJson(`${this.urlValue}/live`, { quiet: true }).then((data) => data && this.apply(data));
    }

    disconnect() {
        clearTimeout(this.timer);
        this.element.removeEventListener('card-files:rotate', this.onPaneRotate);
        this.gone = true;
    }

    async reread() {
        this.over = true;
        this.reading();
        const data = await getJson(`${this.urlValue}/read`, { method: 'POST', quiet: true });
        if (data) this.apply(data);
        else window.toast?.('Не получилось, попробуйте ещё раз');
    }

    rotate({ params }) {
        this.turn(String(params.id));
    }

    // Нажатия подряд копятся и уходят одним запросом через 600 мс; сервер крутит файл и читает карточку снова, поверх полей.
    turn(id) {
        const row = this.rowTargets.find((r) => r.dataset.id === String(id));
        if (!row || row.dataset.state === 'reading') return;
        row.turns = ((row.turns || 0) + 1) % 4;
        clearTimeout(row.turnTimer);
        row.turnTimer = setTimeout(async () => {
            const turns = row.turns;
            row.turns = 0;
            if (!turns) return;
            this.over = true;
            this.reading();
            const body = new FormData();
            body.append('turns', turns);
            const data = await getJson(`${this.urlValue}/${id}/rotate`, { method: 'POST', body, quiet: true });
            if (!data) { window.toast?.('Не получилось повернуть'); return; }
            this.element.dispatchEvent(new CustomEvent('doc-pane:reload', { detail: { id: String(id) } }));
            this.apply(data);
        }, 600);
    }

    reading() {
        for (const row of this.rowTargets) { row.dataset.state = 'reading'; row.classList.add('spark-busy'); }
        if (this.hasRereadTarget) this.rereadTarget.hidden = true;
    }

    poll() {
        clearTimeout(this.timer);
        this.timer = setTimeout(async () => {
            const data = await getJson(`${this.urlValue}/live`, { quiet: true });
            if (this.gone) return;
            data ? this.apply(data) : this.poll();
        }, 2000);
    }

    apply(data) {
        for (const row of this.rowTargets) {
            const state = data.files?.[row.dataset.id]?.state;
            if (!state) continue;
            row.dataset.state = state;
            row.classList.toggle('spark-busy', state === 'reading');
        }
        if (this.hasRereadTarget) this.rereadTarget.hidden = !!data.reading;
        if (data.reading) { this.poll(); return; }
        const over = this.over;
        this.over = false;
        this.fill(data, over);
    }

    // Реквизиты текстом (30.11.2026): вставили или поправили — сервер разбирает тем же разбором, что файлы, и всё встаёт поверх.
    async paste() {
        await new Promise((r) => setTimeout(r, 0));
        const text = this.textTarget.value.trim();
        if (text.length < 10 || text === this.lastText) return;
        this.lastText = text;
        const body = new FormData();
        body.append('text', text);
        const r = await request(`${this.urlValue}/text`, { method: 'POST', body, accept: 'application/json', quiet: true });
        const data = r?.ok ? await r.json().catch(() => null) : null;
        if (!data || !Object.keys(data.fields || {}).length) return window.toast?.('В тексте не нашлось реквизитов');
        await this.fill(data, true, 'Из текста');
    }

    // Прочитанное — в поля формы с подсветкой (fill.js): сверенное и «заново» — поверх, прочее — в пустые.
    async fill(data, over, from = 'Из карточки') {
        const form = this.element.closest('form');
        const fields = data.fields || {};
        if (!form || !Object.keys(fields).length) {
            if (over && Object.values(data.files || {}).every((f) => f.state === 'failed')) window.toast?.('Не получилось прочитать карточку');
            return;
        }
        // Префикс полей — по включённому полю ИНН этой формы (`buyer[inn]`, `owner[inn]`).
        const prefixOf = () => [...form.querySelectorAll('input[name$="[inn]"]')].find((el) => !el.disabled && !el.closest('[hidden]'))?.name.replace(/\[inn\]$/, '');
        // Карточка ИП при «Юр. лицо» (и наоборот) — вид переключается, если его можно менять.
        const kind = data.ip ? 'ip' : 'company';
        const radio = [...form.querySelectorAll('input[type="radio"][name$="[kind]"]')].find((r) => r.value === kind);
        if (radio && !radio.checked && fields.inn) {
            radio.click();
            await new Promise((r) => requestAnimationFrame(r));
        }
        const prefix = prefixOf();
        if (!prefix) return;
        const company = !!live(form, `${prefix}[org]`);
        const sure = filler(form, { overwrite: true });
        const rest = over ? sure : filler(form);
        const checked = new Set(data.checked || []);
        for (const [key, value] of Object.entries(fields)) {
            if (!KEYS[key]) continue;
            const name = key === 'name' ? (company ? 'org' : 'name') : key;
            (checked.has(key) ? sure : rest).plain(`${prefix}[${name}]`, value);
        }
        const count = sure.count + (rest === sure ? 0 : rest.count);
        await sure.run();
        if (rest !== sure) await rest.run();
        this.differs(form, prefix, data.differs || {}, company);
        if (count) window.toast?.(`${from} заполнено полей: ${count}`);
    }

    // Реестр поправил документ: «в документе: …» красным под полем, пока его не тронули.
    differs(form, prefix, differs, company) {
        form.querySelectorAll('.card-differs').forEach((el) => el.remove());
        for (const [key, value] of Object.entries(differs)) {
            const name = key === 'name' ? (company ? 'org' : 'name') : key;
            const el = live(form, `${prefix}[${name}]`);
            const field = el?.closest('.field');
            if (!field) continue;
            const note = document.createElement('p');
            note.className = 'card-differs';
            note.textContent = `в документе: ${value}`;
            field.append(note);
            el.addEventListener('input', () => note.remove(), { once: true });
        }
    }

    async add(event) {
        const files = [...(event.target.files ?? [])];
        if (!files.length) return;
        const body = new FormData();
        files.forEach((f) => body.append('files[]', f));
        body.append('key', this.keyValue);
        this.busy(true);
        const r = await request(this.urlValue, { method: 'POST', body, accept: 'text/html', quiet: true, statuses: [422] });
        this.busy(false);
        event.target.value = '';
        if (!r) return this.fail('Файлы не загрузились');
        if (r.status === 422) {
            const data = await r.json().catch(() => null);
            return this.fail(Object.values(data?.errors ?? {})[0]?.[0] ?? 'Файлы не загрузились');
        }
        this.replace(await r.text());
    }

    async remove({ params }) {
        const body = new FormData();
        body.append('_method', 'DELETE');
        body.append('key', this.keyValue);
        this.busy(true);
        const r = await request(`${this.urlValue}/${params.id}`, { method: 'POST', body, accept: 'text/html', quiet: true });
        this.busy(false);
        if (!r) return this.fail('Не удалилось');
        this.replace(await r.text());
    }

    replace(html) {
        const form = this.element.closest('form');
        const box = document.createElement('div');
        box.innerHTML = html.trim();
        const fresh = box.firstElementChild;
        if (!fresh) return;
        this.element.replaceWith(fresh);
        // Новый блок подключит свой контроллер; поля формы — по его числу файлов.
        const count = Number(fresh.dataset.cardFilesCountValue || 0);
        if (form) this.constructor.relaxForm(form, count > 0);
    }

    relax(on) {
        const form = this.element.closest('form');
        if (form) this.constructor.relaxForm(form, on);
    }

    static relaxForm(form, on) {
        // Звёздочки у полей ИП и организации гаснут вместе с обязательностью (`.card-filed`, app.css).
        form.classList.toggle('card-filed', on);
        form.querySelectorAll('input, textarea, select').forEach((el) => {
            const m = /\[(\w+)\]$/.exec(el.name || '');
            if (!m || !FIELDS.includes(m[1])) return;
            // Только поля ИП и организации (и ФИО ИП); у физлица паспорт обязателен как был.
            const pane = el.closest('[data-reveal-key]');
            const keys = (pane?.dataset.revealKey ?? '').split(' ');
            if (!keys.includes('ip') && !keys.includes('company')) return;
            if (on) {
                if (el.required) { el.dataset.cardRequired = '1'; el.required = false; }
            } else if (el.dataset.cardRequired) {
                el.required = true;
                delete el.dataset.cardRequired;
            }
        });
    }

    busy(on) {
        this.element.classList.toggle('spark-busy', on);
        this.errorTarget.classList.add('hidden');
    }

    fail(text) {
        this.errorTarget.textContent = text;
        this.errorTarget.classList.remove('hidden');
    }
}
