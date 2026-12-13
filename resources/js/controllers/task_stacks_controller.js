import { Controller } from '@hotwired/stimulus';

// Стопки задач (вариант А макетов, 14.12.2026): раскрыта одна — её машины видны (строки без `hidden`, ↑/↓ окна идут по ним), у
// остальных строки спрятаны. Что раскрыто — в адресе (`?open=`): живой морф перечитывает страницу по нему, и раскрытое не сворачивается.
// На ПК (от 1024) раскрыта всегда одна: стопки — колонкой слева, машины — посередине; ничего не выбрано — первая.
export default class extends Controller {
    static targets = ['stack', 'nav'];
    static values = { open: String };

    connect() {
        this.wide = window.matchMedia('(min-width: 1024px)');
        if (!this.openValue && this.wide.matches) this.openValue = this.stackTargets.find((s) => s.querySelector('.task-stack-body'))?.dataset.key || '';
        this.apply();
    }

    toggle(event) {
        const key = event.currentTarget.dataset.key;
        this.openValue = this.openValue === key && !this.wide.matches ? '' : key;
        this.apply();
        const url = new URL(location.href);
        this.openValue ? url.searchParams.set('open', this.openValue) : url.searchParams.delete('open');
        history.replaceState(history.state, '', url);
        // Раскрыли на телефоне — заголовок стопки к верху экрана, машины под ним.
        if (this.openValue && !this.wide.matches) {
            const stack = this.stackTargets.find((s) => s.dataset.key === this.openValue);
            requestAnimationFrame(() => stack?.scrollIntoView({ block: 'start', behavior: 'smooth' }));
        }
    }

    apply() {
        for (const stack of this.stackTargets) {
            const open = stack.dataset.key === this.openValue;
            stack.classList.toggle('is-open', open);
            stack.querySelector('.task-head')?.classList.toggle('is-open', open);
            const body = stack.querySelector('.task-stack-body');
            if (body) body.hidden = !open;
            stack.querySelectorAll('[data-detail-key]').forEach((row) => { row.hidden = !open; });
        }
        for (const nav of this.navTargets) nav.classList.toggle('is-open', nav.dataset.key === this.openValue);
        // ПК: посередине — раздел открытой стопки.
        this.element.querySelectorAll('.task-section').forEach((s) => s.classList.toggle('is-open', !!s.querySelector('.task-stack.is-open')));
    }

    openValueChanged() {
        if (this.stackTargets.length) this.apply();
    }
}
