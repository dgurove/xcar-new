import { Controller } from '@hotwired/stimulus';
import { focusField } from '../keyboard';
import { debounce } from '../lib/debounce';
import { icon } from '../lib/icon';

// Поиск в шапке — один на три хоста (10.10.2026): со второго знака через 150 мс фрейм `global-search` берёт выдачу
// `/search?q=` (устаревший ответ отбрасывает сам фрейм — новый src отменяет прежний запрос). На ПК выдача — выпадающим
// листом под полем, на телефоне — в шторке. ↑/↓ — по строкам `[data-hit]`, Enter — выбранная (иначе первая), Esc —
// закрыть; «/» и ⌘K — фокус в поле из любого места (`hotkey: false` — на странице `/search`, там поле своё). Пустое
// поле — последние запросы пилюлями (ПК), а на экране поиска телефона (`data-rows`, 18.12.2026) — «Недавние» строками: запросы
// и открытые из выдачи машины (название, вторая строка, кадр), «Очистить». «Все ›» стоит в подписи группы, а стрелками идёт
// после её строк.
export default class extends Controller {
    static targets = ['input', 'frame', 'pop', 'recent', 'clear'];
    static values = { url: { type: String, default: '/search' }, hotkey: { type: Boolean, default: true } };

    connect() {
        this.index = -1;
        this.later = debounce((q) => { this.frameTarget.src = `${this.urlValue}?q=${encodeURIComponent(q)}`; }, 150);
        this.onKey = (e) => this.hotkey(e);
        this.onOutside = (e) => { if (this.hasPopTarget && !this.element.contains(e.target)) this.close(); };
        // Выдача по какому запросу на экране: Enter не должен открыть строку прежнего запроса, пока новый ещё в пути.
        this.onLoad = () => { this.index = -1; this.shown = new URL(this.frameTarget.src || '', location.href).searchParams.get('q'); this.mark(); };
        document.addEventListener('keydown', this.onKey);
        document.addEventListener('pointerdown', this.onOutside);
        this.frameTarget.addEventListener('turbo:frame-load', this.onLoad);
        this.renderRecent();
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKey);
        document.removeEventListener('pointerdown', this.onOutside);
        this.frameTarget.removeEventListener('turbo:frame-load', this.onLoad);
        this.later.cancel();
    }

    input() {
        this.later.cancel();
        const q = this.inputTarget.value.trim();
        if (this.hasClearTarget) this.clearTarget.hidden = !this.inputTarget.value;
        if (q.length < 2) {
            this.frameTarget.removeAttribute('src');
            this.frameTarget.innerHTML = '';
            this.shown = null;
            this.renderRecent();
            // Пустой блок не рисуется: без последних запросов показывать нечего.
            if (this.queries().length) this.open(); else this.close();
            return;
        }
        if (this.hasRecentTarget) this.recentTarget.hidden = true;
        this.open();
        this.later(q);
    }

    focus() {
        this.renderRecent();
        if (this.inputTarget.value.trim().length >= 2 || this.queries().length) this.open();
    }

    keydown(event) {
        const hits = this.hits();
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!hits.length) return;
            const step = event.key === 'ArrowDown' ? 1 : -1;
            this.index = (this.index + step + hits.length) % hits.length;
            this.mark();
            hits[this.index].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter') {
            const q = this.inputTarget.value.trim();
            const hit = this.shown === q ? (hits[this.index] ?? hits[0]) : null;
            this.remember(q);
            // Выдача по этому запросу ещё не пришла — форма уходит как есть: поиск страницей `/search?q=`.
            if (!hit) return;
            event.preventDefault();
            hit.click();
        } else if (event.key === 'Escape') {
            if (this.inputTarget.value) {
                this.inputTarget.value = '';
                this.input();
            } else {
                this.close();
                this.inputTarget.blur();
            }
        }
    }

    // Нажатие по строке выдачи — запрос в «последние», а строка машины (или другая) — строкой «Недавних» телефона.
    picked(event) {
        const hit = event.target.closest('[data-hit]');
        if (!hit) return;
        this.remember(this.inputTarget.value.trim());
        if (hit.matches('.search-link') && this.frameTarget.contains(hit)) this.rememberHit(hit);
    }

    clear() {
        this.inputTarget.value = '';
        focusField(this.inputTarget);
        this.input();
    }

    pick(event) {
        this.inputTarget.value = event.params.q;
        focusField(this.inputTarget);
        this.input();
    }

    hotkey(event) {
        const typing = event.target.closest?.('input, textarea, select, [contenteditable]');
        const slash = event.key === '/' && !typing;
        const cmdK = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k';
        if (!this.hotkeyValue || (!slash && !cmdK)) return;
        // Поле на телефоне — в шторке: его открывает своя кнопка, клавиатурой не зовём.
        if (!this.inputTarget.offsetParent) return;
        event.preventDefault();
        this.inputTarget.focus();
        this.inputTarget.select();
    }

    open() {
        if (this.hasPopTarget) this.popTarget.hidden = false;
    }

    close() {
        if (this.hasPopTarget) this.popTarget.hidden = true;
        this.index = -1;
        this.mark();
    }

    hits() {
        return [...this.frameTarget.querySelectorAll('.search-group')].flatMap((g) => [...g.querySelectorAll('.search-rows [data-hit]'), ...g.querySelectorAll('.search-all')]);
    }

    mark() {
        this.hits().forEach((h, i) => h.classList.toggle('is-active', i === this.index));
    }

    // «Недавние»: строка — запрос, объект — открытая строка выдачи { t: название, s: вторая строка, h: адрес, p: кадр, i: силуэт }.
    recent() {
        try { return JSON.parse(localStorage.getItem('search:recent') || '[]').filter((x) => typeof x === 'string' || x?.h); } catch { return []; }
    }

    queries() {
        return this.recent().filter((x) => typeof x === 'string');
    }

    store(list) {
        try { localStorage.setItem('search:recent', JSON.stringify(list.slice(0, 8))); } catch {}
    }

    remember(q) {
        if (q.length < 2) return;
        this.store([q, ...this.recent().filter((x) => x !== q)]);
    }

    rememberHit(link) {
        const href = link.getAttribute('href');
        if (!href) return;
        const img = link.querySelector('.search-pic img');
        const entry = {
            t: link.querySelector('.search-title')?.textContent.trim() ?? '',
            s: [...link.querySelectorAll('.search-line > span')].map((x) => x.textContent.trim()).filter(Boolean).join(', '),
            h: href,
            p: img?.currentSrc || img?.getAttribute('src') || '',
            i: link.querySelector('.search-pic')?.dataset.cat || '',
        };
        if (!entry.t) return;
        this.store([entry, ...this.recent().filter((x) => x?.h !== href)]);
    }

    forget() {
        try { localStorage.removeItem('search:recent'); } catch {}
        this.renderRecent();
    }

    renderRecent() {
        if (!this.hasRecentTarget) return;
        const rows = 'rows' in this.recentTarget.dataset;
        const list = rows ? this.recent() : this.queries().slice(0, 5);
        this.recentTarget.hidden = !list.length || this.inputTarget.value.trim().length >= 2;
        if (!rows) {
            this.recentTarget.replaceChildren(...list.map((q) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'pill';
                b.textContent = q;
                b.dataset.action = 'global-search#pick';
                b.dataset.globalSearchQParam = q;
                return b;
            }));
            return;
        }
        // Экран поиска телефона: группа «Недавние» тем же видом, что выдача.
        const head = document.createElement('div');
        head.className = 'search-group-head';
        head.innerHTML = '<span>Недавние</span><button type="button" class="search-all" data-action="global-search#forget">Очистить</button>';
        const box = document.createElement('div');
        box.className = 'search-rows';
        box.replaceChildren(...list.map((x) => {
            const row = document.createElement('div');
            row.className = 'search-hit';
            const el = document.createElement(typeof x === 'string' ? 'button' : 'a');
            el.className = 'search-link';
            const pic = document.createElement('span');
            const text = document.createElement('span');
            text.className = 'search-text';
            const title = document.createElement('span');
            title.className = 'search-title';
            if (typeof x === 'string') {
                el.type = 'button';
                el.dataset.action = 'global-search#pick';
                el.dataset.globalSearchQParam = x;
                pic.className = 'search-pic is-query';
                pic.innerHTML = icon('search', 'size-5');
                title.textContent = x;
                text.append(title);
            } else {
                el.href = x.h;
                pic.className = x.p || x.i ? 'search-pic' : 'search-pic is-icon';
                if (x.p) {
                    const img = document.createElement('img');
                    img.src = x.p;
                    img.alt = '';
                    img.decoding = 'async';
                    pic.append(img);
                } else {
                    pic.innerHTML = `<span class="car-blank">${icon(x.i || 'cat-car', 'h-auto')}</span>`;
                }
                title.textContent = x.t;
                text.append(title);
                if (x.s) {
                    const line = document.createElement('span');
                    line.className = 'search-line';
                    line.textContent = x.s;
                    text.append(line);
                }
            }
            el.append(pic, text);
            row.append(el);
            return row;
        }));
        this.recentTarget.replaceChildren(head, box);
    }
}
