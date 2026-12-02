import { Controller } from '@hotwired/stimulus';

// «Очистить» у поля текста (`x-ui.field clear`, 01.12.2026, владелец: сотрудники не знают Ctrl+A и стирают текст письма
// бэкспейсом): стирает поле, ставит в него фокус и шлёт `input` — пересчитают те, кто слушает поле (кнопка «Показать менеджеру»).
// Пустое поле — слова нет.
export default class extends Controller {
    static targets = ['input', 'button'];

    clear() {
        this.inputTarget.value = '';
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.inputTarget.focus();
    }

    sync() {
        this.buttonTarget.hidden = this.inputTarget.value === '';
    }
}
