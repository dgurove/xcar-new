import { Controller } from '@hotwired/stimulus';
import { confirmSheet } from '../confirm';

// Доп. запрос поставщику в окне письма (`x-mail.extra-pick`, 01.12.2026; галки — `Offers\ExtraRequest`): шторка со списком,
// поиском и городом; по «Готово» фрейм окна писем перечитывается один раз с `pick[]` и `city`. Ничего не поменяли — шторка
// просто закрывается. Текст уже правили руками — сначала «Пересобрать письмо?», иначе правка пропала бы молча. Правка — ввод в
// самом редакторе (Trix при загрузке сам переписывает поле, по значению не понять).
export default class extends Controller {
    static targets = ['search', 'list', 'option', 'cities', 'city', 'other'];
    static values = { frame: String, base: String, picks: Array, city: String };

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
        const words = this.searchTarget.value.toLowerCase().replaceAll('ё', 'е').split(/\s+/).filter(Boolean);
        let any = false;
        for (const row of this.listTarget.querySelectorAll('[data-extra-option]')) {
            row.hidden = words.length > 0 && !words.every((w) => row.dataset.name.includes(w));
            // Первая видимая строка — без линии сверху (над ней спрятанные).
            row.classList.toggle('extra-first', !row.hidden && !any);
            any ||= !row.hidden;
        }
        this.cities();
        const empty = this.listTarget.querySelector('[data-extra-empty]');
        if (empty) empty.hidden = any;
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
