import { Controller } from '@hotwired/stimulus';

// Разделы крупными заголовками (`x-ui.big-tabs`, 17.11.2026; прежде — заголовки «Работы», 16.11.2026): нажатое слово становится
// текущим сразу, до ответа сервера, — переключение ощущается мгновенным. Сам переход — обычная ссылка Turbo.
export default class extends Controller {
    // Снимок Turbo («Назад») хранит нажатое — на подключении метки снимаются.
    connect() {
        this.element.classList.remove('is-picking');
        this.element.querySelectorAll('.is-picked').forEach((a) => a.classList.remove('is-picked'));
    }

    pick(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey) return;
        // Только цвет: вес (600 у текущей, 400 у серых) меняет пришедшая страница, иначе ряд сдвигался под пальцем (14.12.2026).
        this.element.classList.add('is-picking');
        this.element.querySelectorAll('.big-tab').forEach((a) => a.classList.toggle('is-picked', a === event.currentTarget));
    }
}
