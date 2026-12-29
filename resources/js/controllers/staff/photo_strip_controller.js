import { Controller } from '@hotwired/stimulus';

// Лента кадров одной пачки (`x-ui.photo-pack strip`, 03.12.2026, владелец: «чтобы не было такого, что 300 фоток — и окно не
// грузится; сначала окно, потом фотки по порядку, остальные — только если начнут листать»). У картинок в разметке только
// `data-src`. После первой отрисовки окна грузятся те, что видно в ленте; первая прокрутка расширяет запас на экран вперёд, и
// дальше кадры подтягиваются по порядку по ходу листания. Один наблюдатель на ленту. Морф (ответ правки кадров) не снимает
// уже загруженный `src`, а новые кадры после него берутся под наблюдение.
export default class extends Controller {
    connect() {
        this.ahead = false;
        this.onScroll = () => {
            if (this.ahead) return;
            this.ahead = true;
            this.watch('0px 100% 0px 0px');
        };
        this.element.addEventListener('scroll', this.onScroll, { passive: true });
        this.keep = (e) => {
            if (e.detail?.attributeName === 'src' && e.detail?.mutationType === 'removed' && this.element.contains(e.target)) e.preventDefault();
        };
        document.addEventListener('turbo:before-morph-attribute', this.keep);
        this.onMorph = () => this.watch(this.ahead ? '0px 100% 0px 0px' : '0px');
        document.addEventListener('turbo:morph', this.onMorph);
        this.frame = requestAnimationFrame(() => this.watch('0px'));
    }

    disconnect() {
        cancelAnimationFrame(this.frame);
        this.io?.disconnect();
        this.element.removeEventListener('scroll', this.onScroll);
        document.removeEventListener('turbo:before-morph-attribute', this.keep);
        document.removeEventListener('turbo:morph', this.onMorph);
    }

    watch(margin) {
        this.io?.disconnect();
        const left = [...this.element.querySelectorAll('img[data-src]:not([src])')];
        if (!left.length) return;
        const load = (img) => { img.src = img.dataset.src; this.io.unobserve(img); };
        this.io = new IntersectionObserver((entries) => {
            const due = entries.filter((e) => e.isIntersecting).map((e) => e.target);
            if (!due.length) return;
            due.forEach(load);
            // Пролистнули рывком — пропущенные позади тоже, после видимых: лента без дыр.
            const imgs = [...this.element.querySelectorAll('img[data-src]')];
            const last = Math.max(...due.map((img) => imgs.indexOf(img)));
            imgs.slice(0, last).filter((img) => !img.hasAttribute('src')).forEach(load);
        }, { root: this.element, rootMargin: margin });
        left.forEach((img) => this.io.observe(img));
    }
}
