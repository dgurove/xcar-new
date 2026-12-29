import { Controller } from '@hotwired/stimulus';

// Шторка «Заморозить доступ» страницы менеджера (03.12.2026, `admin/users/freeze-list`): фильтр-чипы «Поставщик ▾» и «Что ждём ▾»
// тем же видом, что `x-ui.facet-chip` списков — галки с числом (по строкам при другом чипе), всё отмечено — без фильтра,
// «Исключить все» / «Выбрать все», «Показать N»; выбрано — значение лаймом и ×. Закрыли без «Показать» — галки как были.
// Скрытая строка снимается и в форму не уходит: заморозить можно только то, что видно. «Выбрать все» / «Снять все» — видимые, на кнопке — сколько.
export default class extends Controller {
    static targets = ['chip', 'chipOn', 'chipLabel', 'option', 'tick', 'allOpts', 'show', 'row', 'box', 'all', 'label', 'submit'];

    connect() {
        this.applied = {};   // группа → выбранные значения; нет ключа — без фильтра
        // Шторка (телефон) закрывается `close`, поповер у чипа (ПК) — `toggle`.
        this.element.querySelectorAll('dialog').forEach((d) => {
            d.addEventListener('close', () => this.revert(d));
            d.addEventListener('toggle', (e) => { if (e.newState === 'closed') this.revert(d); });
        });
        this.refresh();
    }

    // Галки группы → выбор: все отмечены — без фильтра.
    picked(group) {
        const ticks = this.tickTargets.filter((t) => t.dataset.group === group);
        const on = ticks.filter((t) => t.checked).map((t) => t.value);
        return on.length === ticks.length ? null : on;
    }

    matches(row, filters, skip = null) {
        return Object.entries(filters).every(([g, values]) => g === skip || values.includes(row.dataset[g]));
    }

    tick(e) { this.count(e.currentTarget.dataset.group); }

    every(e) {
        const group = e.currentTarget.dataset.group;
        const ticks = this.tickTargets.filter((t) => t.dataset.group === group);
        const all = ticks.every((t) => t.checked);
        ticks.forEach((t) => { t.checked = !all; });
        this.count(group);
    }

    // «Показать N» и «Выбрать все / Исключить все» по галкам открытой группы.
    count(group) {
        const pending = { ...this.applied };
        const p = this.picked(group);
        if (p) pending[group] = p; else delete pending[group];
        const n = this.rowTargets.filter((r) => this.matches(r, pending)).length;
        const btn = this.showTargets.find((b) => b.dataset.group === group);
        if (btn) { btn.querySelector('.nums').textContent = n; btn.disabled = !n; }
        const allBtn = this.allOptsTargets.find((b) => b.dataset.group === group);
        if (allBtn) allBtn.textContent = this.tickTargets.filter((t) => t.dataset.group === group).every((t) => t.checked) ? 'Исключить все' : 'Выбрать все';
    }

    show(e) {
        const group = e.currentTarget.dataset.group;
        const p = this.picked(group);
        if (p) this.applied[group] = p; else delete this.applied[group];
        const d = e.currentTarget.closest('dialog');
        if (d?.matches(':popover-open')) d.hidePopover(); else d?.close();
        this.refresh();
    }

    clear(e) {
        delete this.applied[e.currentTarget.dataset.group];
        this.refresh();
    }

    revert(dialog) {
        dialog.querySelectorAll('[data-freeze-filter-target="tick"]').forEach((t) => {
            const values = this.applied[t.dataset.group];
            t.checked = !values || values.includes(t.value);
        });
        const group = dialog.querySelector('[data-group]')?.dataset.group;
        if (group) this.count(group);
    }

    refresh() {
        // Строки списка.
        this.rowTargets.forEach((row) => {
            const shown = this.matches(row, this.applied);
            row.hidden = !shown;
            const box = row.querySelector('input[type=checkbox]');
            if (box) {
                if (!shown) box.checked = false;
                box.disabled = !shown;
            }
        });
        // Числа вариантов — по строкам при другом чипе; пустых вариантов не видно.
        this.optionTargets.forEach((o) => {
            const g = o.dataset.group;
            const n = this.rowTargets.filter((r) => r.dataset[g] === o.dataset.value && this.matches(r, this.applied, g)).length;
            o.querySelector('[data-count]').textContent = n;
            o.hidden = !n;
        });
        // Чипы: выбрано — значение (одно) или «N поставщика», лаймом с ×.
        this.chipOnTargets.forEach((on) => {
            const g = on.dataset.group;
            const values = this.applied[g];
            const plain = this.chipTargets.find((c) => c.dataset.group === g);
            on.hidden = !values;
            if (plain) plain.hidden = !!values;
            if (values) {
                const label = values.length === 1
                    ? this.optionTargets.find((o) => o.dataset.group === g && o.dataset.value === values[0])?.querySelector('[data-label]')?.textContent
                    : `${on.dataset.title}: ${values.length}`;
                on.querySelector('[data-freeze-filter-target="chipLabel"]').textContent = label ?? on.dataset.title;
            }
        });
        [...new Set(this.tickTargets.map((t) => t.dataset.group))].forEach((g) => this.count(g));
        this.sync();
    }

    all() {
        const boxes = this.visibleBoxes();
        const every = boxes.every((b) => b.checked);
        boxes.forEach((b) => { b.checked = !every; });
        this.sync();
    }

    sync() {
        const boxes = this.visibleBoxes();
        const n = boxes.filter((b) => b.checked).length;
        if (this.hasAllTarget) {
            this.allTarget.hidden = !boxes.length;
            this.allTarget.textContent = boxes.length && n === boxes.length ? 'Снять все' : 'Выбрать все';
        }
        if (this.hasLabelTarget) this.labelTarget.textContent = n ? `Заморозить (${n})` : 'Заморозить';
        if (this.hasSubmitTarget) this.submitTarget.disabled = !n;
    }

    visibleBoxes() {
        return this.boxTargets.filter((b) => !b.disabled && !b.closest('[hidden]'));
    }
}
