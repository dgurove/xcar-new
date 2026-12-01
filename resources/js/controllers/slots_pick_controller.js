import { Controller } from '@hotwired/stimulus';

// Выбор дня подписания (`x-deal.signing-slots`, 01.12.2026; до того сетка «день × час»): без отметок кнопка неактивна; ряд, что листается вбок,
// затухает справа,
// пока есть куда листать (`is-end` — дошли до конца или всё влезло).
export default class extends Controller {
    static targets = ['row', 'submit'];
    static values = { label: String };

    connect() {
        this.update();
        this.rowTargets.forEach((row) => this.mark(row));
        this.resize = () => this.rowTargets.forEach((row) => this.mark(row));
        window.addEventListener('resize', this.resize, { passive: true });
    }

    disconnect() {
        window.removeEventListener('resize', this.resize);
    }

    update() {
        const n = this.element.querySelectorAll('input[name="slots[]"]:checked').length;
        this.submitTarget.disabled = n === 0;
        this.submitTarget.textContent = this.labelValue;
    }

    edge(event) {
        this.mark(event.currentTarget);
    }

    mark(row) {
        row.classList.toggle('is-end', row.scrollLeft + row.clientWidth >= row.scrollWidth - 2);
    }
}
