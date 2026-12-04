import { Controller } from '@hotwired/stimulus';

// Порядок вариантов в окне варианта B2B и переключатель вариантов страницы (04.12.2026, `admin/b2b/show`): капсула с вариантами листается вбок, если не помещается;
// край гаснет только с той стороны, где есть ещё (is-left / is-right), текущий вариант — в видимой части. Пересчёт — при
// подключении, прокрутке, открытии окна (размер был 0) и после морфа («‹» / «›» перерисовывают страницу, окно открыто).
export default class extends Controller {
    connect() {
        this.onMorph = () => this.show();
        document.addEventListener('turbo:morph', this.onMorph);
        this.resize = new ResizeObserver(() => this.show());
        this.resize.observe(this.element);
        this.show();
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this.onMorph);
        this.resize?.disconnect();
    }

    show() {
        const el = this.element;
        const cur = el.querySelector('.is-current, [aria-current]');
        if (cur && el.scrollWidth > el.clientWidth) {
            const left = cur.offsetLeft;
            if (left < el.scrollLeft || left + cur.offsetWidth > el.scrollLeft + el.clientWidth) {
                el.scrollLeft = left - (el.clientWidth - cur.offsetWidth) / 2;
            }
        }
        this.edges();
    }

    edges() {
        const el = this.element;
        el.classList.toggle('is-left', el.scrollLeft > 1);
        el.classList.toggle('is-right', el.scrollLeft + el.clientWidth < el.scrollWidth - 1);
    }
}
