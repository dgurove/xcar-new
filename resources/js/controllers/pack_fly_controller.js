import { Controller } from '@hotwired/stimulus';
import { reduce } from '../sheet';

// Стопка кадров `x-ui.photo-pack` (03.12.2026, просьба CRM: «чтобы красиво с анимацией разворачивались»). Нажатие — шторка
// открывается, кадры стопки вылетают на свои клетки плитки (двойники в своём слое поверх всего — popover над модальной
// шторкой), остальные видимые клетки проявляются волной на месте (все из обложки — каша на ПК). Кадр меняет форму 2:1 → квадрат
// без растяжения: двойник размером клетки, масштаб по ширине карточки и `clip-path: inset(… round R)` по её высоте; анимируются
// только transform, clip-path, filter и opacity. Шторка на это время проявляется, а не выезжает (`is-flying`), чтобы места
// клеток стояли. Закрытие (`is-closing` ставит sheet.js — любой путь: «×», жест, затемнение, «Назад») — обратно в стопку,
// потом стопка пружинит. Без движения (`prefers-reduced-motion`) — просто шторка.
const MAX = 20;
const OUT = { duration: 480, step: 22, easing: 'cubic-bezier(.25, 1.12, .4, 1)' };
const BACK = { duration: 380, step: 12, easing: 'cubic-bezier(.32, .72, .25, 1)' };

export default class extends Controller {
    static targets = ['stack'];

    connect() {
        this.dialog = this.element.querySelector('dialog');
        if (!this.dialog) return;
        this.watch = new MutationObserver(() => {
            if (this.flown && this.dialog.classList.contains('is-closing')) this.back();
        });
        this.watch.observe(this.dialog, { attributes: true, attributeFilter: ['class'] });
        this.onClose = () => this.reset();
        this.dialog.addEventListener('close', this.onClose);
    }

    disconnect() {
        this.watch?.disconnect();
        this.dialog?.removeEventListener('close', this.onClose);
        this.layer?.remove();
    }

    get sheet() {
        return this.application.getControllerForElementAndIdentifier(this.element, 'sheet');
    }

    open(event) {
        const cards = this.cards();
        const fly = !reduce.matches && cards.length && this.dialog && 'showPopover' in HTMLElement.prototype;
        if (!fly) { this.sheet?.open(event); return; }
        const from = this.rects(cards);
        this.dialog.classList.add('is-flying');
        this.sheet?.open(event);
        if (!this.dialog.open) { this.dialog.classList.remove('is-flying'); return; }
        const cells = this.visibleCells();
        if (!cells.length) return;
        const flying = cells.filter((c) => from.has(c.dataset.id));
        this.wave(cells.filter((c) => !from.has(c.dataset.id)));
        const layer = flying.length ? this.makeLayer() : null;
        if (!layer) return;
        this.flown = true;
        this.stackTarget.classList.add('is-away');
        let left = flying.length;
        flying.forEach((cell, k) => {
            const to = cell.getBoundingClientRect();
            const ghost = this.ghost(layer, cell, to, MAX - k);
            const start = this.pose(from.get(cell.dataset.id), to);
            cell.classList.add('fly-hold');
            const anim = ghost.animate([start, this.rest()], { duration: OUT.duration, delay: k * OUT.step, easing: OUT.easing, fill: 'backwards' });
            anim.onfinish = anim.oncancel = () => {
                cell.classList.remove('fly-hold');
                ghost.remove();
                if (--left === 0) this.dropLayer(layer);
            };
        });
    }

    // Остальные клетки (и «добавить») — волной сверху вниз, пока кадры стопки в полёте.
    wave(cells) {
        const add = this.dialog.querySelector('.photo-add');
        [add, ...cells].filter(Boolean).forEach((c, k) => c.animate(
            [{ opacity: 0, transform: 'scale(.9)' }, { opacity: 1, transform: 'none' }],
            { duration: 360, delay: 90 + k * 16, easing: 'cubic-bezier(.2, .8, .2, 1)', fill: 'backwards' },
        ));
    }

    // Обратно в стопку: кадры стопки, что видно в шторке сейчас, — к своим карточкам; остальное гаснет со шторкой.
    back() {
        this.flown = false;
        const cards = this.cards();
        const to = cards.length ? this.rects(cards) : null;
        const cells = to ? this.visibleCells().filter((c) => to.has(c.dataset.id)) : [];
        const layer = cells.length ? this.makeLayer() : null;
        if (!layer) { this.land(); return; }
        let left = cells.length;
        cells.forEach((cell, k) => {
            const at = cell.getBoundingClientRect();
            const ghost = this.ghost(layer, cell, at, MAX - k);
            cell.classList.add('fly-hold');
            const anim = ghost.animate([this.rest(), this.pose(to.get(cell.dataset.id), at)], { duration: BACK.duration, delay: k * BACK.step, easing: BACK.easing, fill: 'forwards' });
            anim.onfinish = anim.oncancel = () => {
                if (--left > 0) return;
                this.land();
                // Двойники держат последний кадр, пока стопка не встала под ними.
                requestAnimationFrame(() => this.dropLayer(layer));
            };
        });
    }

    land() {
        if (!this.hasStackTarget) return;
        const s = this.stackTarget;
        s.classList.remove('is-away');
        if (!s.classList.contains('photo-stack')) return;
        s.classList.remove('is-settling');
        void s.offsetWidth;
        s.classList.add('is-settling');
        s.addEventListener('animationend', () => s.classList.remove('is-settling'), { once: true });
    }

    // Шторку закрыли мимо анимации (без движения, морф, `close()` напрямую) — стопка на месте, клетки видны.
    reset() {
        this.dialog?.classList.remove('is-flying');
        this.dialog?.querySelectorAll('.fly-hold').forEach((c) => c.classList.remove('fly-hold'));
        if (this.flown) { this.flown = false; this.land(); }
    }

    // Карточки стопки или кадры ленты (`data-fly`), что видно в её коробке: у ленты — те, что сейчас на экране.
    cards() {
        if (!this.hasStackTarget) return [];
        const box = this.stackTarget.getBoundingClientRect();
        return [...this.stackTarget.querySelectorAll('[data-fly]')].filter((c) => {
            const r = c.getBoundingClientRect();
            return r.width > 0 && r.right > box.left + 1 && r.left < box.right - 1;
        });
    }

    rects(cards) {
        const map = new Map();
        cards.forEach((c) => {
            const r = c.getBoundingClientRect();
            const style = getComputedStyle(c);
            const entry = { rect: r, radius: parseFloat(style.borderTopLeftRadius) * (r.height / (c.offsetHeight || r.height)) || 0, filter: style.filter };
            map.set(c.dataset.id, entry);
        });
        map.cover = map.get(cards[0].dataset.id);
        return map;
    }

    // Клетки с кадром, что видно в шторке (не больше MAX), — в порядке плитки.
    visibleCells() {
        if (!this.dialog?.open) return [];
        const box = this.dialog.getBoundingClientRect();
        return [...this.dialog.querySelectorAll('.photo-cell[data-id]')].filter((c) => {
            const r = c.getBoundingClientRect();
            return r.width > 0 && r.bottom > box.top && r.top < box.bottom && c.querySelector('img');
        }).slice(0, MAX);
    }

    makeLayer() {
        const layer = document.createElement('div');
        layer.className = 'pack-fly';
        layer.setAttribute('popover', 'manual');
        layer.setAttribute('aria-hidden', 'true');
        document.body.append(layer);
        try { layer.showPopover(); } catch { layer.remove(); return null; }
        this.layer = layer;
        return layer;
    }

    dropLayer(layer) {
        try { layer.hidePopover(); } catch { /* уже снят */ }
        layer.remove();
        if (this.layer === layer) this.layer = null;
    }

    ghost(layer, cell, r, z) {
        const g = document.createElement('div');
        g.className = 'pack-fly-ghost';
        Object.assign(g.style, { left: `${r.left}px`, top: `${r.top}px`, width: `${r.width}px`, height: `${r.height}px`, zIndex: z });
        const src = cell.querySelector('img');
        const img = document.createElement('img');
        img.src = src.currentSrc || src.src;
        img.alt = '';
        g.append(img);
        layer.append(g);
        return g;
    }

    rest() {
        return { transform: 'translate(0px, 0px) scale(1)', clipPath: 'inset(0px 0px 0px 0px round 0px)', filter: 'brightness(1)', opacity: 1 };
    }

    // Двойник размером клетки `to` поставить так, чтобы видимая часть совпала с карточкой `from`: масштаб по стороне, что
    // упирается, лишнее срезать поровну, скругление — в своих единицах.
    pose(from, to) {
        const f = from.rect;
        let s, ix = 0, iy = 0;
        if (f.width / f.height >= to.width / to.height) {
            s = f.width / to.width;
            iy = (to.height - f.height / s) / 2;
        } else {
            s = f.height / to.height;
            ix = (to.width - f.width / s) / 2;
        }
        const tx = f.left - to.left - s * ix;
        const ty = f.top - to.top - s * iy;
        const brightness = /brightness\(([\d.]+)\)/.exec(from.filter ?? '')?.[1] ?? 1;
        return {
            transform: `translate(${tx}px, ${ty}px) scale(${s})`,
            clipPath: `inset(${iy}px ${ix}px ${iy}px ${ix}px round ${from.radius / s}px)`,
            filter: `brightness(${brightness})`,
            opacity: 1,
        };
    }
}
