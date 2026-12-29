import { Controller } from '@hotwired/stimulus';
import { confirmSheet } from '../../confirm';
import { post } from '../../lib/http';

// Доп. запрос поставщику в окне письма (`x-mail.extra-pick`, 01.12.2026; галки — `Offers\ExtraRequest`): шторка со списком,
// поиском и городом; по «Готово» фрейм окна писем перечитывается один раз с `pick[]` и `city`. Ничего не поменяли — шторка
// просто закрывается. Текст уже правили руками — сначала «Пересобрать письмо?», иначе правка пропала бы молча. Правка — ввод в
// самом редакторе (Trix при загрузке сам переписывает поле, по значению не понять).
// Новый вариант — прямо здесь (15.12.2026, `AddExtraRequest`): первая строка «Новый запрос», набрали в поиске и не нашли —
// «Добавить «…»»; экран той же шторки с полем «Что попросить», «Добавить» — строка встаёт отмеченной последней.
const key = (s) => String(s).toLowerCase().replaceAll('ё', 'е').trim();

// Фраза после «Просьба»: без «Просьба» в начале и точки в конце, первая буква строчная, кроме сокращений («ПТС») —
// как `ExtraRequest::tidy`.
const tidy = (raw) => {
    let s = String(raw).replace(/\s+/g, ' ').trim().replace(/^просьба\s+/i, '').replace(/[\s.,;]+$/, '');
    if (s.length > 1 && s[1] === s[1].toLowerCase()) s = s[0].toLowerCase() + s.slice(1);
    return s;
};

export default class extends Controller {
    static targets = ['search', 'list', 'option', 'cities', 'city', 'other', 'adder', 'adderText', 'pick', 'pane', 'phrase', 'sample', 'error', 'title', 'back', 'doneFoot', 'addFoot'];
    static values = { frame: String, base: String, picks: Array, city: String, add: String };

    connect() {
        // Редактор и его запасное поле (`x-ui.editor`: пока Trix не пришёл, пишут в textarea).
        this.editors = [...(this.element.closest('form')?.querySelectorAll('trix-editor, [data-editor-plain]') ?? [])];
        this.dirty = false;
        this.onEdit = () => { this.dirty = true; };
        this.editors.forEach((el) => ['keydown', 'paste', 'cut', 'drop'].forEach((t) => el.addEventListener(t, this.onEdit)));
    }

    disconnect() {
        this.editors.forEach((el) => ['keydown', 'paste', 'cut', 'drop'].forEach((t) => el.removeEventListener(t, this.onEdit)));
    }

    filter() {
        const q = tidy(this.searchTarget.value);
        const words = key(this.searchTarget.value).split(/\s+/).filter(Boolean);
        const exact = q && this.rows().some((r) => r.dataset.phrase === key(q) || r.dataset.title === key(q));
        // Первая строка: «Новый запрос», при поиске — «Добавить «…»»; нашли ровно это — её нет.
        this.adderTarget.hidden = !!exact;
        this.adderTextTarget.textContent = q ? `Добавить «${q}»` : 'Новый запрос';
        let any = !this.adderTarget.hidden;
        for (const row of this.rows()) {
            row.hidden = words.length > 0 && !words.every((w) => row.dataset.name.includes(w));
            // Первая видимая строка — без линии сверху (над ней спрятанные).
            row.classList.toggle('extra-first', !row.hidden && !any);
            any ||= !row.hidden;
        }
        this.cities();
    }

    rows() {
        return [...this.listTarget.querySelectorAll('[data-extra-option]')];
    }

    // Enter в поиске: нашлась одна строка — отметить её, иначе — добавить набранное.
    enter() {
        const seen = this.rows().filter((r) => !r.hidden);
        if (this.searchTarget.value.trim() && seen.length === 1) { const box = seen[0].querySelector('input'); box.checked = true; box.dispatchEvent(new Event('change', { bubbles: true })); return; }
        if (!this.adderTarget.hidden && this.searchTarget.value.trim()) this.compose();
    }

    // Экран «Новый запрос» той же шторки; набранное в поиске — уже в поле.
    compose() {
        this.adding(true);
        this.phraseTarget.value = tidy(this.searchTarget.value);
        this.preview();
        requestAnimationFrame(() => this.phraseTarget.focus());
    }

    back() {
        this.adding(false);
    }

    adding(on) {
        this.pickTarget.hidden = on;
        this.doneFootTarget.hidden = on;
        this.paneTarget.hidden = !on;
        this.addFootTarget.hidden = !on;
        this.backTarget.hidden = !on;
        this.titleTarget.textContent = on ? 'Новый запрос' : 'Доп. запрос';
        this.errorTarget.hidden = true;
    }

    preview() {
        this.sampleTarget.textContent = `Просьба ${tidy(this.phraseTarget.value) || '…'}.`;
        this.errorTarget.hidden = true;
    }

    say(text) {
        this.errorTarget.textContent = text;
        this.errorTarget.hidden = false;
        this.phraseTarget.focus();
    }

    async add() {
        if (this.busy) return;
        const phrase = tidy(this.phraseTarget.value);
        if (!phrase) { this.say('Нужно написать, что попросить'); return; }
        this.busy = true;
        try {
            const r = await post(this.addValue, { phrase }, { statuses: [422] });
            if (!r) return;
            const data = await r.json().catch(() => null);
            if (r.status === 422) { this.say(data?.errors?.phrase?.[0] ?? data?.message ?? 'Не получилось'); return; }
            if (!data?.id) return;
            const row = this.optionTargets.find((o) => o.value === String(data.id))?.closest('[data-extra-option]') ?? this.listTarget.appendChild(this.row(data));
            const box = row.querySelector('input');
            if (!box.checked) { box.checked = true; box.dispatchEvent(new Event('change', { bubbles: true })); }
            this.searchTarget.value = '';
            this.filter();
            this.back();
            requestAnimationFrame(() => row.scrollIntoView({ block: 'nearest' }));
        } finally {
            this.busy = false;
        }
    }

    // Строка нового варианта — той же разметкой, что рисует сервер (`x-mail.extra-pick`).
    row({ id, name, body }) {
        const label = document.createElement('label');
        label.className = 'row row-check';
        label.dataset.extraOption = '';
        label.dataset.name = key(`${name} ${body}`);
        label.dataset.title = key(name);
        label.dataset.phrase = key(tidy(body));
        const text = document.createElement('span');
        text.className = 'min-w-0 flex-1';
        text.textContent = name;
        const check = document.createElement('span');
        check.className = 'check';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.value = String(id);
        input.dataset.composeRequestsTarget = 'option';
        check.append(input);
        label.append(text, check);
        return label;
    }

    // Города — под отмеченной строкой с городом, пока она видна.
    cities() {
        const box = this.optionTargets.find((o) => 'cityOption' in o.dataset);
        if (!box || !this.hasCitiesTarget) return;
        this.citiesTarget.hidden = !box.checked || !!box.closest('[data-extra-option]')?.hidden;
    }

    // Радио без имени (шторка внутри формы письма, в отправку не идёт) — один выбор руками; «Другой» очищается.
    chose(e) {
        this.cityTargets.forEach((r) => { if (r !== e.currentTarget) r.checked = false; });
        if (this.hasOtherTarget) this.otherTarget.value = '';
    }

    typed() {
        if (this.otherTarget.value.trim()) this.cityTargets.forEach((r) => { r.checked = false; });
    }

    picked() {
        const ids = this.optionTargets.filter((o) => o.checked).map((o) => o.value);
        const cityOn = this.optionTargets.some((o) => o.checked && 'cityOption' in o.dataset);
        const city = cityOn ? (this.cityTargets.find((r) => r.checked)?.value ?? (this.hasOtherTarget ? this.otherTarget.value.trim() : '')) : '';
        return { ids, city };
    }

    async apply() {
        const { ids, city } = this.picked();
        const same = ids.join(',') === this.picksValue.join(',') && (city === this.cityValue || (city === '' && !ids.length));
        if (same) { this.close(); return; }
        if (this.dirty && !(await confirmSheet('Пересобрать письмо?', { text: 'Текст, поправленный руками, заменится', label: 'Пересобрать' }))) return;
        const url = new URL(this.baseValue, location.origin);
        ids.forEach((id) => url.searchParams.append('pick[]', id));
        if (city) url.searchParams.set('city', city);
        this.close();
        const frame = document.getElementById(this.frameValue);
        if (frame) frame.src = url.pathname + url.search;
    }

    close() {
        this.application.getControllerForElementAndIdentifier(this.element, 'sheet')?.close();
    }
}
