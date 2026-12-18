import { Controller } from '@hotwired/stimulus';
import * as overlays from '../overlays';
import { focusField } from '../keyboard';

// Экран поиска телефона (`x-search.screen`, 18.12.2026): кружок справа от таб-бара открывает слой поверх страницы, «×» и
// «Назад» (свайп, Android) закрывают. Слой — запись в истории (`overlays.js`), как шторка: таб таб-бара закрывает его через
// `overlays.clear()`. Фокус в поле — в том же касании (иначе iOS не покажет клавиатуру) и путём полей листа (`focusField`):
// поле заранее встаёт на ожидаемую клавиатуру, iOS экран не двигает. Узел постоянный (data-turbo-permanent) — переход по
// строке выдачи закрывает слой сам. Набранное остаётся до следующего открытия, как в iOS.
const ID = 'search';

export default class extends Controller {
    static targets = ['orb', 'layer', 'scroll'];

    connect() {
        this.onVisit = (e) => {
            // Перечитывание той же страницы (живое обновление) слой не трогает; переход — закрывает.
            const same = e.detail.action === 'replace' && new URL(e.detail.url, location.href).pathname === location.pathname;
            if (!same && this.isOpen()) this.hide();
        };
        document.addEventListener('turbo:visit', this.onVisit);
    }

    disconnect() {
        document.removeEventListener('turbo:visit', this.onVisit);
    }

    isOpen() {
        return !this.layerTarget.hidden;
    }

    open() {
        if (this.isOpen()) return;
        this.layerTarget.hidden = false;
        document.documentElement.classList.add('search-open');
        const input = this.element.querySelector('input[type=search]');
        focusField(input);
        input.select?.();
        overlays.open(`sheet:${ID}`, { close: () => this.hide(), alive: () => this.element.isConnected && this.isOpen() });
    }

    close() {
        if (!this.isOpen()) return;
        overlays.shut(`sheet:${ID}`);
        this.hide();
    }

    hide() {
        this.layerTarget.hidden = true;
        document.documentElement.classList.remove('search-open');
        document.activeElement?.blur?.();
    }
}
