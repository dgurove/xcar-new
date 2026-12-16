import { Controller } from '@hotwired/stimulus';

// Стопки задач (вариант А макетов, 14.12.2026): раскрыта одна — её машины видны (строки без `hidden`, ↑/↓ окна идут по ним), у
// остальных строки спрятаны. Что раскрыто — в адресе (`?open=`): живой морф перечитывает страницу по нему, и раскрытое не сворачивается.
// На ПК (от 1024) раскрыта всегда одна: стопки — колонкой слева, машины — посередине; ничего не выбрано — первая.
// Пачка (16.12.2026) — машины во фрейме, что грузится по раскрытию (`data-src` → `src`, `tasks/batch`), а не со страницей.
export default class extends Controller {
    static targets = ['stack', 'nav'];
    static values = { open: String };

    connect() {
        this.wide = window.matchMedia('(min-width: 1024px)');
        if (!this.openValue && this.wide.matches) {
            this.openValue = this.stackTargets.find((s) => s.querySelector('.task-stack-body'))?.dataset.key || '';
            // Раскрытая сама — тоже в адрес: живой морф и строки по ответу (`X-Live-Rows`) рисуют машины пачки только по `?open=`,
            // без него середина пустела (ревью 16.12.2026).
            if (this.openValue) this.remember();
        }
        this.apply();
    }

    toggle(event) {
        const key = event.currentTarget.dataset.key;
        this.openValue = this.openValue === key && !this.wide.matches ? '' : key;
        this.apply();
        this.remember();
        // Раскрыли на телефоне — заголовок стопки к верху экрана, машины под ним.
        if (this.openValue && !this.wide.matches) {
            const stack = this.stackTargets.find((s) => s.dataset.key === this.openValue);
            requestAnimationFrame(() => stack?.scrollIntoView({ block: 'start', behavior: 'smooth' }));
        }
    }

    // Что раскрыто — в адрес; «Ещё» длинной пачки (`more`) — только её, у другой стопки снимается.
    remember() {
        const url = new URL(location.href);
        if (url.searchParams.get('open') !== this.openValue) url.searchParams.delete('more');
        url.searchParams.delete('batch');
        this.openValue ? url.searchParams.set('open', this.openValue) : url.searchParams.delete('open');
        history.replaceState(history.state, '', url);
    }

    apply() {
        for (const stack of this.stackTargets) {
            const open = stack.dataset.key === this.openValue;
            stack.classList.toggle('is-open', open);
            stack.querySelector('.task-head')?.classList.toggle('is-open', open);
            const body = stack.querySelector('.task-stack-body');
            if (body) body.hidden = !open;
            const frame = open && stack.querySelector('turbo-frame[data-src]:not([src])');
            if (frame) frame.src = frame.dataset.src;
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
