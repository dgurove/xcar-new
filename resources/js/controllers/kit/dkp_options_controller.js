import { Controller } from '@hotwired/stimulus';
import { openSheet, closeSheet } from '../../sheet';

// Выбор вида договора перед скачиванием (`x-deal.dkp-options`): тумблеры правят адрес ссылки «Скачать», само скачивание — `file`.
// Ссылка, а не форма: окно стоит и внутри чужих форм. Выбор не запоминается — каждое открытие с умолчания приложения.
export default class extends Controller {
    // Закрыли — к умолчанию сразу: сдвинутый тумблер внутри чужой формы читался бы её несохранённой правкой. `close` не всплывает.
    connect() {
        this.onClose = (event) => this.reset(event.target);
        this.element.addEventListener('close', this.onClose, true);
    }

    disconnect() {
        this.element.removeEventListener('close', this.onClose, true);
    }

    async open(event) {
        event.preventDefault();
        event.stopPropagation();
        const d = this.element.querySelector(`dialog[data-format="${event.params.format}"]`);
        if (!d) return;
        // Из меню «Word / PDF» — сначала закрыть меню: его закрытие после открытия сняло бы запись «Назад» у окна.
        const menu = event.currentTarget.closest('dialog.sheet-actions');
        if (menu?.matches(':popover-open')) menu.hidePopover();
        else if (menu?.open) await closeSheet(menu);
        openSheet(d);
    }

    reset(d) {
        if (!d.dataset.format) return;
        d.querySelectorAll('input[data-param]').forEach((box) => { box.checked = box.defaultChecked; });
        this.write(d);
    }

    update(event) {
        this.write(event.currentTarget.closest('dialog'));
    }

    picked(event) {
        if (event.target.closest('a[download]')) closeSheet(event.currentTarget.closest('dialog'));
    }

    write(d) {
        const link = d.querySelector('a[download]');
        const url = new URL(link.href);
        d.querySelectorAll('input[data-param]').forEach((box) => url.searchParams.set(box.dataset.param, box.checked ? '1' : '0'));
        link.href = url.href;
    }
}
