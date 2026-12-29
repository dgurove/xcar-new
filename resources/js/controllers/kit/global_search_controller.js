import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { focusField } from '../../keyboard';
import { debounce } from '../../lib/debounce';
import { csrf, request } from '../../lib/http';
import { setAddress } from '../../lib/address';

// Поиск — один на четыре хоста, раздел «Поиск» (экран `/search`, 18.12.2026: на телефоне — таб в капсуле, на ПК — вход капсулой
// в шапке, `launch`; выпадающего списка под полем шапки больше нет — владелец: «как и на телефоне, на весь экран»). Поле под
// заголовком, как App Store; со второго знака через 150 мс фрейм берёт выдачу `/search?q=` (устаревший ответ отбрасывает сам
// фрейм — новый src отменяет прежний запрос); пустое поле — история с сервера (`Search\Recent`): открытые лентой, запросы
// строками. Адрес идёт за выдачей (`setAddress`): «Назад» возвращает ту же выдачу и вкладку, таб — чистый поиск. ↑/↓ — по строкам
// `[data-hit]`, Enter — выбранная (иначе выдача по набранному сразу), Esc — стереть, потом убрать фокус; «/» и ⌘K — на экран
// поиска из любого места, на нём — в поле. На ПК поле в фокусе сразу. Открыли строку — она и запрос уходят в историю
// (`sendBeacon`, переход его не обрывает); прежняя история из localStorage браузера уходит на сервер один раз.
const LEGACY = 'search:recent';

export default class extends Controller {
    static targets = ['input', 'frame', 'clear', 'bar'];
    static values = { url: { type: String, default: '/search' }, launch: { type: Boolean, default: false } };

    connect() {
        this.onKey = (e) => this.hotkey(e);
        document.addEventListener('keydown', this.onKey);
        this.carry();
        // Вход в шапке ПК: только «/» и ⌘K и перенос старой истории.
        if (this.launchValue) return;
        this.index = -1;
        this.shown = this.inputTarget.value.trim();
        this.later = debounce((q) => this.load(q), 150);
        this.onLoad = () => this.loaded();
        // Листают выдачу — клавиатура уходит, как в поиске iOS.
        this.onTouch = () => { if (document.activeElement === this.inputTarget) this.inputTarget.blur(); };
        this.frameTarget.addEventListener('turbo:frame-load', this.onLoad);
        this.frameTarget.addEventListener('touchmove', this.onTouch, { passive: true });
        // ПК (мышь и клавиатура): поле сразу в фокусе, курсор в конце — пришли печатать. На телефоне клавиатура — по касанию.
        if (matchMedia('(hover: hover) and (pointer: fine)').matches) {
            const end = this.inputTarget.value.length;
            this.inputTarget.focus({ preventScroll: true });
            this.inputTarget.setSelectionRange?.(end, end);
            this.toggle(true);
        }
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKey);
        if (this.launchValue) return;
        this.frameTarget.removeEventListener('turbo:frame-load', this.onLoad);
        this.frameTarget.removeEventListener('touchmove', this.onTouch);
        this.later.cancel();
    }

    // Выдача по запросу (пустой — история). Тот же адрес второй раз фрейм сам не грузит — перечитать.
    load(q) {
        const src = new URL(q ? `${this.urlValue}?q=${encodeURIComponent(q)}` : this.urlValue, location.href).href;
        if (this.frameTarget.src === src) this.frameTarget.reload();
        else this.frameTarget.src = src;
    }

    loaded() {
        this.index = -1;
        const url = new URL(this.frameTarget.src || this.urlValue, location.href);
        this.shown = url.searchParams.get('q') ?? '';
        this.mark();
        setAddress(url.pathname + url.search);
    }

    input() {
        this.later.cancel();
        const q = this.inputTarget.value.trim();
        this.toggle();
        if (q.length < 2) {
            // История — один раз на переход к пустому полю, а не на каждую букву.
            if (this.shown !== '') this.load('');
            return;
        }
        this.later(q);
    }

    // Поле раздела в фокусе — «Отмена» справа.
    activate() {
        this.toggle(true);
    }

    // Повторное нажатие на таб «Поиск» (`tabbar_controller`): клавиатура тем же касанием, набранное выделено.
    summon() {
        focusField(this.inputTarget);
        this.inputTarget.select?.();
        this.toggle(true);
    }

    // «Отмена»: запрос стёрт, клавиатура убрана, на экране снова история.
    cancel() {
        this.later.cancel();
        this.inputTarget.value = '';
        this.inputTarget.blur();
        this.toggle(false);
        if (this.shown !== '') this.load('');
    }

    toggle(active) {
        const filled = this.inputTarget.value !== '';
        if (this.hasClearTarget) this.clearTarget.hidden = !filled;
        if (this.hasBarTarget) this.barTarget.toggleAttribute('data-active', active ?? (filled || document.activeElement === this.inputTarget));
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
            this.remember(q);
            // «Найти» — выдача по набранному сразу (на телефоне и клавиатура прочь); строку открывает только выбранная стрелками.
            event.preventDefault();
            const hit = this.shown === q && this.index >= 0 ? hits[this.index] : null;
            if (hit) { hit.click(); return; }
            this.later.cancel();
            if (q.length >= 2 && this.shown !== q) this.load(q);
            if (!matchMedia('(hover: hover) and (pointer: fine)').matches) this.inputTarget.blur();
        } else if (event.key === 'Escape') {
            if (this.inputTarget.value) {
                this.inputTarget.value = '';
                this.input();
            } else {
                this.inputTarget.blur();
            }
        }
    }

    // Нажали строку выдачи — запрос и сама строка (`data-remember`) уходят в историю.
    picked(event) {
        const hit = event.target.closest('[data-hit]');
        if (!hit || !this.frameTarget.contains(hit)) return;
        this.remember(this.inputTarget.value.trim());
        if (hit.matches('[data-remember]')) this.rememberHit(hit);
    }

    clear() {
        this.inputTarget.value = '';
        focusField(this.inputTarget);
        this.input();
    }

    // Недавний запрос: выдача по нему сразу.
    pick(event) {
        const q = event.params.q;
        this.inputTarget.value = q;
        this.toggle(true);
        this.remember(q);
        this.later.cancel();
        this.load(q);
    }

    // «/» и ⌘K: из любого места — на экран поиска (вход в шапке ПК), на нём — в поле с выделенным запросом.
    hotkey(event) {
        const typing = event.target.closest?.('input, textarea, select, [contenteditable]');
        const slash = event.key === '/' && !typing;
        const cmdK = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k';
        if (!slash && !cmdK) return;
        event.preventDefault();
        if (this.launchValue) { Turbo.visit(this.urlValue); return; }
        this.inputTarget.focus();
        this.inputTarget.select();
        this.toggle(true);
    }

    hits() {
        const top = [...this.frameTarget.querySelectorAll('.search-top[data-hit]')];
        return [...top, ...[...this.frameTarget.querySelectorAll('.search-group')].flatMap((g) => [...g.querySelectorAll('.search-rows [data-hit]:not(.search-top)'), ...g.querySelectorAll('.search-all')])];
    }

    mark() {
        this.hits().forEach((h, i) => h.classList.toggle('is-active', i === this.index));
    }

    send(data) {
        try {
            navigator.sendBeacon(`${this.urlValue}/recents`, new Blob([JSON.stringify({ _token: csrf(), ...data })], { type: 'application/json' }));
        } catch {}
    }

    remember(q) {
        if (q.length >= 2) this.send({ q });
    }

    // Строка «Недавно открытых» — как её видел человек: название, вторая строка, кадр (w320 из srcset выдачи — уже в кэше), значок.
    rememberHit(link) {
        const href = link.getAttribute('href');
        const title = link.querySelector('.search-title')?.textContent.trim();
        if (!href || !title) return;
        const img = link.querySelector('img[data-photo]');
        const set = img?.getAttribute('srcset')?.split(',').map((s) => s.trim().split(/\s+/)) ?? [];
        // Вторая строка — «где» (номер убытка с буквой вендора в ленте лишний); нет её — сам номер.
        const rest = [...link.querySelectorAll('.search-line > span:not(.search-ref)')].map((x) => x.textContent.trim()).filter(Boolean).join(', ');
        const ref = link.querySelector('.search-ref .ref-line > span:last-of-type')?.textContent.trim();
        this.send({
            href,
            title,
            sub: rest || ref || '',
            photo: set.find(([, w]) => w === '320w')?.[0] ?? img?.getAttribute('src') ?? '',
            icon: link.dataset.icon || '',
        });
    }

    // История до 18.12.2026 жила в localStorage браузера — один раз на сервер, ключ стирается; раздел перечитывает историю.
    async carry() {
        let list;
        try { list = JSON.parse(localStorage.getItem(LEGACY) || 'null'); } catch { list = null; }
        if (!Array.isArray(list)) return;
        const items = list.map((x) => (typeof x === 'string' ? x : x?.h ? { title: x.t, sub: x.s, href: x.h, photo: x.p, icon: x.i } : null)).filter(Boolean);
        const r = items.length ? await request(`${this.urlValue}/recents`, { method: 'POST', json: { items }, quiet: true }) : true;
        if (!r) return;
        try { localStorage.removeItem(LEGACY); } catch {}
        if (!this.launchValue && items.length && this.shown === '') this.load('');
    }
}
