import { Controller } from '@hotwired/stimulus';
import { placeMenu } from '../lib/menu-place';

// Небольшое меню под кнопкой (вид списка): popover в top layer — закрывается
// кликом мимо и Esc сам; место (`lib/menu-place.js`) считаем от той кнопки,
// что нажали (без выбора вида их две, видна одна).
export default class extends Controller {
    static targets = ['list'];

    toggle(event) {
        const list = this.listTarget;
        if (list.matches(':popover-open')) { list.hidePopover(); return; }
        list.showPopover();
        // Пункты, что грузятся по открытию (`x-ui.links`): адрес из data-src — ленивый фрейм стоил наблюдателя на строку.
        list.querySelectorAll('turbo-frame[data-src]:not([src])').forEach((frame) => { frame.src = frame.dataset.src; });
        placeMenu(list, event.currentTarget);
        list.querySelector('[aria-current]')?.focus({ preventScroll: true });
    }

    // Пункт-переход без <a> (меню внутри ссылки — значок связи x-ui.links): адрес в data-href, другой хост — без Turbo.
    go(event) {
        event.preventDefault();
        this.close();
        window.location.href = event.currentTarget.dataset.href;
    }

    // Пункт-действие без <button> (то же меню внутри ссылки): отправляет форму вне ссылки по id в data-form —
    // подтверждение Turbo у формы срабатывает и так.
    submit(event) {
        event.preventDefault();
        this.close();
        document.getElementById(event.currentTarget.dataset.form)?.requestSubmit();
    }

    close() {
        if (this.listTarget.matches(':popover-open')) this.listTarget.hidePopover();
    }

    disconnect() { this.close(); }
}
