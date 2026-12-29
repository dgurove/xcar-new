import { Controller } from '@hotwired/stimulus';
import { chime, unlockChime } from '../../lib/chime';

// Уведомления капсулами (18.11.2026, начальник: «слева, не огромными»): лицо, машина, коротко что — одной строкой. Разметку рисует
// сервер (`x-ui.banner`), приходит она живым каналом (live.js: notice, chat) в window.notify({id, subject, important, sound, surface, html}).
// ПК и планшет (от 768) — стопка у левого нижнего угла, новая ниже, видно восемь, остальные — «Ещё N» над стопкой; наведение
// разворачивает капсулу вширь (CSS); телефон — сверху во всю ширину, старые выглядывают из-под новой. Обычная уходит сама через 6 с (наведение и касание держат), со звуком (sound: новые предложения) звенит и тоже
// уходит сама, важная звенит и висит, пока её не нажмут, не закроют крестиком или не смахнут (вправо на ПК, вверх на
// телефоне). Карточка об объекте одна: новая о нём заменяет прежнюю, а открытый где угодно объект закрывает её во всех
// вкладках (notices-read). Закрытие в одной вкладке закрывает и в остальных (BroadcastChannel); важные переживают
// перезагрузку вкладки (sessionStorage).
// Телефон — как уведомления iOS (16.12.2026, владелец: «пачкой не копятся, не висят, просто приходят и уходят»): на экране одна
// карточка, новая сменяет прежнюю, любая (и важная) уходит сама через TTL; что пришло — в ленте уведомлений, после
// перезагрузки карточки не встают.
// Узел постоянный (data-turbo-permanent): переходы Turbo карточки не трогают. Здесь же — число непрочитанного в
// названии вкладки (meta badge-count: `User::badgeCount` — на сайте чаты и ход по сделкам).
const TTL = 6000;
// Ключ памяти вкладки — с видом карточки: прежние карточки (до капсул) после перезагрузки не встают.
const KEEP = 'xcar.banners.2';

export default class extends Controller {
    static targets = ['clear', 'more'];

    connect() {
        this.timers = new Map();
        this.wide = matchMedia('(min-width: 768px)');
        window.notify = (detail) => this.show(detail);
        window.noticesRead = (subjects) => this.read(subjects);
        unlockChime();
        try {
            this.channel = new BroadcastChannel('xcar-banners');
            this.channel.onmessage = (e) => e.data?.close && this.close(this.find(e.data.close), { quiet: true });
        } catch {}
        this.restore();
        this.clock = setInterval(() => this.times(), 30_000);
        this.onTitle = () => this.title();
        ['turbo:load', 'turbo:render', 'badges:updated'].forEach((name) => document.addEventListener(name, this.onTitle));
        this.titleWatch = new MutationObserver(this.onTitle);
        this.titleWatch.observe(document.head, { childList: true, subtree: true, characterData: true });
        this.title();
    }

    disconnect() {
        clearInterval(this.clock);
        this.channel?.close();
        this.titleWatch?.disconnect();
        ['turbo:load', 'turbo:render', 'badges:updated'].forEach((name) => document.removeEventListener(name, this.onTitle));
    }

    // Пришла карточка: чужого приложения — мимо (парковка отдельно от CRM и сайта), уже есть — мимо, о том же
    // объекте — заменяет прежнюю.
    show(detail, { restored = false } = {}) {
        if (!detail?.html || !this.mine(detail) || this.find(detail.id)) return;
        if (restored && this.phone()) return;
        const template = document.createElement('template');
        template.innerHTML = detail.html;
        const el = template.content.firstElementChild;
        if (!el) return;
        this.link(el, detail.hrefs, detail.sheets);
        if (detail.subject) this.element.querySelectorAll('.banner').forEach((old) => old.dataset.subject === detail.subject && this.drop(old));
        if (restored) el.classList.add('is-restored');
        // Телефон: прежняя уходит вверх, новая встаёт на её место — стопки нет. Другим вкладкам не сообщаем: на ПК стопка своя.
        if (this.phone()) this.element.querySelectorAll('.banner:not(.is-leaving)').forEach((old) => this.close(old, { quiet: true }));
        this.element.append(el);
        this.wire(el);
        this.times();
        this.layout();
        if (detail.important && !this.phone()) {
            this.keep();
            restored || chime(detail.id);
        } else if (detail.important) {
            chime(detail.id);
            this.arm(el, TTL);
        } else {
            if (detail.sound && !restored) chime(detail.id);
            this.arm(el, TTL);
        }
    }

    // Адрес — под это приложение (NoticeLink на сервере: путь сайта в CRM ведёт в CRM); чужой хост — полной загрузкой.
    // Сделка — шторкой, если она есть на странице (XCAR Tasks, лента уведомлений CRM и сайта, 29.11.2026, `TasksView::sheet`).
    link(el, hrefs, sheets) {
        const a = el.querySelector('.banner-main');
        const here = document.querySelector('meta[name="surface"]')?.content || 'site';
        const sheet = sheets?.[here];
        if (a && sheet && document.querySelector('[data-controller~="deal-sheet"]')) {
            a.setAttribute('href', sheet);
            a.dataset.dealSheet = '';
            a.dataset.turbo = 'false';
            return;
        }
        const href = hrefs?.[here];
        if (!a || !href) return;
        a.setAttribute('href', href);
        if (/^https?:/.test(href) && new URL(href).host !== location.host) a.dataset.turbo = 'false';
    }

    phone() {
        return !this.wide.matches;
    }

    mine({ surface, notice, only }) {
        const here = document.querySelector('meta[name="surface"]')?.content || 'site';
        if (only && only !== here) return false;
        // XCAR Tasks — лента CRM и сайта: их карточки уведомлений и здесь. Тосты без строки ленты (письмо в ящик, импорт, файлы)
        // и карточки чата — нет: нажатие увело бы на ленту, а сообщение чата и так придёт строкой ленты.
        if (here === 'tasks') return !!notice && (!surface || surface === 'crm');
        return surface ? surface === here : here !== 'park';
    }

    find(id) {
        return id ? [...this.element.querySelectorAll('.banner')].find((el) => el.dataset.bannerId === id) : null;
    }

    read(subjects) {
        if (!subjects?.length) return;
        this.element.querySelectorAll('.banner').forEach((el) => subjects.includes(el.dataset.subject) && this.close(el, { quiet: true }));
    }

    // Закрыть все — кнопка над стопкой на ПК.
    clearAll() {
        this.element.querySelectorAll('.banner:not(.is-leaving)').forEach((el) => this.close(el));
    }

    wire(el) {
        el.querySelector('.banner-close')?.addEventListener('click', (e) => { e.preventDefault(); this.close(el); });
        // Нажатие ведёт на объект (ссылка сама, Turbo или полной загрузкой на чужой хост) и закрывает карточку.
        el.querySelector('.banner-main')?.addEventListener('click', (e) => {
            if (el.dataset.dragged) { e.preventDefault(); return; }
            this.close(el);
        });
        el.addEventListener('mouseenter', () => this.hold(el));
        el.addEventListener('mouseleave', () => this.release(el));
        this.swipe(el);
    }

    // Смахивание: на ПК влево — к краю, откуда пришла (мышью или двумя пальцами по тачпаду), на телефоне вверх. Не дотянули — назад.
    swipe(el) {
        let start = null;
        let moved = 0;
        el.addEventListener('pointerdown', (e) => {
            if (e.button !== 0 || e.target.closest('.banner-close')) return;
            start = { x: e.clientX, y: e.clientY, t: Date.now() };
            moved = 0;
            delete el.dataset.dragged;
            this.hold(el);
        });
        el.addEventListener('pointermove', (e) => {
            if (!start) return;
            const d = this.wide.matches ? Math.min(0, e.clientX - start.x) : Math.min(0, e.clientY - start.y);
            if (!el.dataset.dragged && Math.abs(d) < 6) return;
            if (!el.dataset.dragged) { el.dataset.dragged = '1'; el.setPointerCapture?.(e.pointerId); el.classList.add('is-dragging'); }
            moved = d;
            el.style.translate = this.wide.matches ? `${d}px 0` : `0 ${d}px`;
            if (this.wide.matches) el.style.opacity = String(Math.max(0.2, 1 + d / 300));
        });
        const end = () => {
            if (!start) return;
            const fast = Math.abs(moved) / Math.max(1, Date.now() - start.t) > 0.5;
            start = null;
            el.classList.remove('is-dragging');
            if (el.dataset.dragged && (Math.abs(moved) > (this.wide.matches ? 90 : 36) || (fast && Math.abs(moved) > 20))) {
                this.close(el);
            } else {
                el.style.translate = '';
                el.style.opacity = '';
                this.release(el);
            }
            // Клик после перетаскивания не должен открывать объект — флажок живёт до него.
            setTimeout(() => delete el.dataset.dragged, 0);
        };
        el.addEventListener('pointerup', end);
        el.addEventListener('pointercancel', end);
        let wheel = 0;
        let wheelTimer = null;
        el.addEventListener('wheel', (e) => {
            if (!this.wide.matches || Math.abs(e.deltaX) <= Math.abs(e.deltaY)) return;
            e.preventDefault();
            wheel += Math.abs(e.deltaX);
            el.style.translate = `${-Math.min(wheel, 120)}px 0`;
            clearTimeout(wheelTimer);
            if (wheel > 80) { this.close(el); return; }
            wheelTimer = setTimeout(() => { wheel = 0; el.style.translate = ''; }, 180);
        }, { passive: false });
    }

    arm(el, ms) {
        clearTimeout(this.timers.get(el));
        this.timers.set(el, setTimeout(() => this.close(el, { quiet: true }), ms));
    }

    hold(el) {
        clearTimeout(this.timers.get(el));
    }

    release(el) {
        if ((!('important' in el.dataset) || this.phone()) && el.isConnected && !el.classList.contains('is-leaving')) this.arm(el, 2500);
    }

    // Закрыть с анимацией; quiet — не сообщать другим вкладкам (они узнали сами или это истекла обычная).
    close(el, { quiet = false } = {}) {
        if (!el || el.classList.contains('is-leaving')) return;
        clearTimeout(this.timers.get(el));
        this.timers.delete(el);
        el.classList.add('is-leaving');
        el.style.translate = '';
        el.style.opacity = '';
        // Тревога «нет покупателя» не исчезает, а сворачивается в красную капсулу шапки: причина ещё не устранена.
        if (el.classList.contains('banner--alarm')) this.toAlarm(el);
        const gone = () => { el.remove(); this.layout(); };
        el.addEventListener('animationend', gone, { once: true });
        setTimeout(gone, 450);
        if (!quiet) this.channel?.postMessage({ close: el.dataset.bannerId });
        this.keep(el);
    }

    // Полёт карточки в капсулу тревоги: сжимается к её месту в шапке (видимой на этой ширине).
    toAlarm(el) {
        const pill = [...document.querySelectorAll('[data-alarm-button]:not([hidden])')].find((b) => b.offsetParent);
        if (!pill) return;
        const from = el.getBoundingClientRect(), to = pill.getBoundingClientRect();
        el.classList.add('is-to-alarm');
        el.style.transformOrigin = 'center';
        el.style.transform = `translate(${to.left + to.width / 2 - (from.left + from.width / 2)}px, ${to.top + to.height / 2 - (from.top + from.height / 2)}px) scale(${Math.max(0.08, to.width / from.width)})`;
    }

    // Без анимации — карточку заменила новая о том же объекте.
    drop(el) {
        clearTimeout(this.timers.get(el));
        this.timers.delete(el);
        el.remove();
    }

    // Глубина в стопке: 0 — новая. На ПК видно восемь капсул (остальные — «Ещё N»), на телефоне — новая и две под ней.
    layout() {
        const all = [...this.element.querySelectorAll('.banner:not(.is-leaving)')].reverse();
        const room = this.wide.matches ? 8 : 3;
        all.forEach((el, depth) => {
            el.style.setProperty('--depth', depth);
            el.dataset.depth = depth;
            el.toggleAttribute('data-buried', depth >= room);
        });
        if (all[0]) this.element.style.setProperty('--top-h', `${all[0].offsetHeight}px`);
        this.element.dataset.count = String(all.length);
        if (this.hasClearTarget) this.clearTarget.hidden = all.length < 2;
        if (this.hasMoreTarget) {
            this.moreTarget.hidden = all.length <= room;
            this.moreTarget.textContent = `Ещё ${all.length - room}`;
        }
    }

    // «сейчас», «5 мин», дальше время.
    times() {
        this.element.querySelectorAll('.banner').forEach((el) => {
            const at = Date.parse(el.dataset.at || '');
            const time = el.querySelector('.banner-time');
            if (!at || !time) return;
            const min = Math.floor((Date.now() + (window.clockOffset || 0) - at) / 60_000);
            time.textContent = min < 1 ? 'сейчас' : min < 60 ? `${min} мин` : new Date(at).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
        });
    }

    // Важные карточки — в память вкладки, чтобы пережить полную перезагрузку.
    keep(closing = null) {
        try {
            const items = [...this.element.querySelectorAll('.banner[data-important]')].filter((el) => el !== closing && !el.classList.contains('is-leaving'))
                .map((el) => ({ id: el.dataset.bannerId, subject: el.dataset.subject || null, important: true, surface: document.querySelector('meta[name="surface"]')?.content, html: this.bare(el) }));
            sessionStorage.setItem(KEEP, JSON.stringify(items));
        } catch {}
    }

    // Разметка карточки без следов стопки — только у самой карточки: у вложенных `style` свой (размер аватара 44 px),
    // прежняя замена строкой стирала и его, и восстановленная после перезагрузки карточка выходила с огромным аватаром.
    bare(el) {
        const copy = el.cloneNode(true);
        copy.removeAttribute('style');
        delete copy.dataset.depth;
        delete copy.dataset.buried;
        copy.classList.remove('is-restored');
        return copy.outerHTML;
    }

    restore() {
        let items = [];
        try { items = JSON.parse(sessionStorage.getItem(KEEP) || '[]'); } catch {}
        const day = Date.now() - 86_400_000;
        items.filter((item) => Date.parse(new DOMParser().parseFromString(item.html, 'text/html').querySelector('.banner')?.dataset.at || '') > day)
            .forEach((item) => this.show(item, { restored: true }));
    }

    title() {
        const n = Number(document.querySelector('meta[name="badge-count"]')?.content || 0);
        const base = document.title.replace(/^\(\d+\+?\) /, '');
        const next = n > 0 ? `(${n > 99 ? '99+' : n}) ${base}` : base;
        if (document.title !== next) document.title = next;
    }
}
