import { Controller } from '@hotwired/stimulus';

// Вводная новой закупки (10.12.2026, `x-purchase.intro`): раз на закупку, сервер знает, видел ли человек (`users.purchase_intro`).
// Открывается сама, когда страница встала и поверх нет другого окна; круг светит на вкладку «Закупка» (на ПК — на её кнопку в
// шапке), карточка встаёт над ней (или под ней) с хвостиком. Любая кнопка закрывает и отмечает «видел»; после — вкладка вздрагивает.

const reduce = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const visible = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };

export default class extends Controller {
    static targets = ['dialog', 'card', 'spot', 'count'];
    static values = { seen: String, anchor: String };

    connect() {
        this.timer = setTimeout(() => this.open(), 700);
        this.onResize = () => this.place();
    }

    disconnect() {
        clearTimeout(this.timer);
        removeEventListener('resize', this.onResize);
    }

    anchor() {
        const sel = `a[href="${this.anchorValue}"]`;
        return [...document.querySelectorAll(`#tabbar ${sel}, .header ${sel}`)].find(visible) ?? null;
    }

    open() {
        // Поверх другого окна (заморозка, шторка) не встаём: подождём, пока его закроют; вкладку спрятали — откроемся, когда вернутся.
        if (document.hidden || document.querySelector('dialog[open]') || !this.dialogTarget.isConnected) {
            this.timer = setTimeout(() => this.open(), 1500);
            return;
        }
        this.dialogTarget.showModal();
        this.place();
        addEventListener('resize', this.onResize);
        this.countUp();
    }

    place() {
        const a = this.anchor();
        const vw = innerWidth, vh = innerHeight, pad = 6;
        const spot = this.spotTarget.style, card = this.cardTarget;
        const w = Math.min(380, vw - 24);
        if (!a) {
            // Вкладки не видно (узкая шапка без кнопки) — круг прячем, карточка посередине.
            spot.setProperty('--sw', '0px');
            spot.setProperty('--sh', '0px');
            spot.setProperty('--sx', `${vw / 2}px`);
            spot.setProperty('--sy', `${vh / 2}px`);
            card.classList.remove('is-above', 'is-below');
            card.style.setProperty('--cw', `${w}px`);
            card.style.setProperty('--cx', `${(vw - w) / 2}px`);
            card.style.setProperty('--cy', `${Math.max(16, vh / 2 - card.offsetHeight / 2)}px`);
            card.style.setProperty('--cb', 'auto');
            return;
        }
        const r = a.closest('.tab')?.querySelector('.tab-mark')?.getBoundingClientRect() ?? a.getBoundingClientRect();
        const box = a.closest('.tab') ? a.getBoundingClientRect() : r;
        // Круг на телефоне — вокруг капсулы с подписью, на ПК — капсулой вокруг кнопки шапки.
        const round = !!a.closest('.tab');
        const size = round ? Math.max(box.width, box.height - 4) + pad : 0;
        const sw = round ? size : r.width + pad * 2, sh = round ? size : r.height + pad * 2;
        const cx = box.left + box.width / 2, cy = box.top + box.height / 2;
        spot.setProperty('--sw', `${sw}px`);
        spot.setProperty('--sh', `${sh}px`);
        spot.setProperty('--sx', `${cx - sw / 2}px`);
        spot.setProperty('--sy', `${cy - sh / 2}px`);
        spot.setProperty('--sr', '999px');
        const left = Math.min(Math.max(12, cx - w / 2), vw - w - 12);
        card.style.setProperty('--cw', `${w}px`);
        card.style.setProperty('--cx', `${left}px`);
        card.style.setProperty('--nx', `${Math.min(Math.max(28, cx - left), w - 28)}px`);
        const above = cy > vh / 2;
        card.classList.toggle('is-above', above);
        card.classList.toggle('is-below', !above);
        card.style.setProperty('--cb', above ? `${vh - (cy - sh / 2) + 14}px` : 'auto');
        card.style.setProperty('--cy', above ? 'auto' : `${cy + sh / 2 + 14}px`);
    }

    countUp() {
        if (!this.hasCountTarget || reduce()) return;
        const el = this.countTarget, to = Number(el.dataset.to) || 0;
        if (to < 2) return;
        const start = performance.now() + 650, dur = 900;
        el.textContent = '0';
        const tick = (now) => {
            const t = Math.min(1, Math.max(0, (now - start) / dur));
            el.textContent = Math.round(to * (1 - (1 - t) ** 3)).toLocaleString('ru-RU');
            if (t < 1) this.frame = requestAnimationFrame(tick);
        };
        this.frame = requestAnimationFrame(tick);
    }

    // Отметка «видел» — до перехода и закрытия, чтобы пережила уход со страницы.
    mark() {
        if (this.marked) return;
        this.marked = true;
        const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        fetch(this.seenValue, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, keepalive: true }).catch(() => {});
    }

    go(event) {
        this.mark();
        // Круг на вкладке — тоже вход: ведёт туда же, куда кнопка.
        if (event.currentTarget === this.spotTarget) {
            event.preventDefault();
            const href = this.cardTarget.querySelector('.pi-go')?.getAttribute('href');
            this.close(() => href && window.Turbo?.visit(href));
            return;
        }
        this.close(null, false);
    }

    later(event) {
        event?.preventDefault();
        this.mark();
        this.close(() => this.bump());
    }

    // Нажатие мимо карточки и круга — как «Позже».
    outside(event) {
        if (event.target === this.dialogTarget) this.later(event);
    }

    close(then = null, animate = true) {
        cancelAnimationFrame(this.frame);
        removeEventListener('resize', this.onResize);
        const d = this.dialogTarget;
        const done = () => { d.classList.remove('is-closing'); if (d.open) d.close(); then?.(); };
        if (!animate || reduce()) return done();
        d.classList.add('is-closing');
        setTimeout(done, 300);
    }

    bump() {
        const a = this.anchor();
        const el = a?.closest('.tab') ?? a;
        if (!el || reduce()) return;
        el.classList.remove('pi-bump');
        void el.offsetWidth;
        el.classList.add('pi-bump');
        setTimeout(() => el.classList.remove('pi-bump'), 1000);
    }
}
