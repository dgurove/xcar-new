import { Controller } from '@hotwired/stimulus';
import { popped, togglePop } from '../../lib/pop';

// Небольшое меню под кнопкой (вид списка): popover в top layer — закрывается
// кликом мимо и Esc сам; место (`lib/pop.js`) считаем от той кнопки,
// что нажали (без выбора вида их две, видна одна).
export default class extends Controller {
    static targets = ['list'];

    toggle(event) {
        const list = this.listTarget;
        // `data-align="end"` — правым краем по кнопке; `data-room` — сколько места снизу достаточно, чтобы не открываться вверх.
        const { align, room } = list.dataset;
        if (!togglePop(list, event.currentTarget, { swallow: true, end: align === 'end', room: Number(room) || Infinity })) return;
        // Пункты, что грузятся по открытию (`x-ui.links`): адрес из data-src — ленивый фрейм стоил наблюдателя на строку.
        list.querySelectorAll('turbo-frame[data-src]:not([src])').forEach((frame) => { frame.src = frame.dataset.src; });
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
        if (popped(this.listTarget)) this.listTarget.hidePopover();
    }

    disconnect() { this.close(); }
}
