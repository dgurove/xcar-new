import { Controller } from '@hotwired/stimulus';

// Длинный текст — до высоты из стилей, дальше «Показать полностью» (лента «Прочитать письма», 27.12.2026). Письмо в iframe подгоняет
// высоту само и позже — следим за размером содержимого.
export default class extends Controller {
    static targets = ['body', 'more'];

    connect() {
        this.observer = new ResizeObserver(() => this.fit());
        this.observer.observe(this.bodyTarget.firstElementChild ?? this.bodyTarget);
        this.fit();
    }

    disconnect() {
        this.observer?.disconnect();
    }

    fit() {
        if (this.opened) return;
        const long = this.bodyTarget.scrollHeight > this.bodyTarget.clientHeight + 24;
        this.moreTarget.hidden = !long;
        this.bodyTarget.classList.toggle('is-long', long);
    }

    open() {
        this.opened = true;
        this.bodyTarget.classList.add('is-open');
        this.bodyTarget.classList.remove('is-long');
        this.moreTarget.hidden = true;
    }
}
