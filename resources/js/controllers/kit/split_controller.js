import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { request } from '../../lib/http';
import { onMorphElement } from '../../lib/morph-guard';
import { refreshPage } from '../../live';

// Список чатов и открытый чат рядом (от 1024): строки ведут в фрейм chat-screen, адрес
// меняется (advance), выделение строки — по адресу. На телефоне ссылки обычные:
// фрейма на экране нет, страница чата открывается целиком.
//
// Шустро, как в Telegram (12.12.2026):
// - сервер отвечает фрейму только перепиской (`Chats\ChatFrame`), а страница открытого чата несёт список ленивым фреймом
//   chat-rows — на телефоне колонка скрыта и не грузится;
// - последние фреймы чатов помнятся (FRAMES): нажатие на строку сразу ставит запомненный, лента сама дочитывает «после N»
//   и отмечает прочитанное (`chat_controller#connect`), настоящий фрейм приходит следом и встаёт морфом, лента остаётся
//   на том же расстоянии от низа;
// - новое сообщение, правка, прочтение двигают одну строку (`live:chat-row` → `{base}/rows?ids=`), а не страницу:
//   строка встаёт на место по `data-order` (непрочитанные своей стороны выше, дальше свежие), как в `list()` сервера.
const FRAMES = 20;
const frames = new Map(); // адрес чата → разметка фрейма (последние FRAMES, свежие в конце)
let framesOf = null;      // чьи фреймы: другой человек (вход, «Войти как») — память с нуля

const keyOf = (href) => { const u = new URL(href, location.href); return u.pathname + u.search; };
const who = () => document.querySelector('meta[name="user-id"]')?.content ?? '';

function remember(key, html) {
    if (framesOf !== who()) { frames.clear(); framesOf = who(); }
    if (!key || !html.includes('chat-page')) return;
    frames.delete(key);
    frames.set(key, html);
    while (frames.size > FRAMES) frames.delete(frames.keys().next().value);
}

const recalled = (key) => (framesOf === who() ? frames.get(key) : undefined);

export default class extends Controller {
    static values = { rows: String };

    connect() {
        this.media = matchMedia('(min-width: 1024px)');
        this.apply = () => this.element.querySelectorAll('a.chat-row').forEach((a) => this.media.matches ? (a.dataset.turboFrame = 'chat-screen') : delete a.dataset.turboFrame);
        // Открытый чат прочитан (сервер отметил его при загрузке фрейма) — у его строки гаснут бейдж и жирное имя.
        this.mark = () => this.element.querySelectorAll('a.chat-row').forEach((a) => {
            const current = new URL(a.getAttribute('href'), location.href).pathname === location.pathname;
            a.toggleAttribute('aria-current', current);
            if (current) {
                a.querySelector('.badge')?.remove();
                a.querySelector('.font-medium')?.classList.remove('font-medium');
            }
        });
        // Подгрузился ленивый список (строкам — фрейм переписки, открытой — выделение) или переписка.
        this.loaded = (e) => {
            if (e.target.id === 'chat-rows') this.apply();
            this.mark();
        };
        this.media.addEventListener('change', this.apply);
        document.addEventListener('turbo:frame-load', this.loaded);
        this.onRender = (e) => this.render(e);
        document.addEventListener('turbo:before-frame-render', this.onRender);
        this.onFetch = (e) => this.put(e);
        document.addEventListener('turbo:before-fetch-request', this.onFetch);
        this.onRow = (e) => this.queue(e.detail?.chat);
        document.addEventListener('live:chat-row', this.onRow);
        this.element.addEventListener('click', this.onClick = (e) => this.click(e));
        this.apply();
        // Что сейчас в переписке (адрес меняется только с приходом настоящего фрейма, а запомненный встаёт раньше).
        this.shown = keyOf(location.href);
        // Экран, открытый целиком, — тоже в память: вернуться к нему из соседнего чата — сразу.
        const pane = this.pane();
        if (pane?.querySelector('.chat-page') && this.media.matches) remember(this.shown, pane.innerHTML);
    }

    disconnect() {
        this.media.removeEventListener('change', this.apply);
        document.removeEventListener('turbo:frame-load', this.loaded);
        document.removeEventListener('turbo:before-frame-render', this.onRender);
        document.removeEventListener('turbo:before-fetch-request', this.onFetch);
        document.removeEventListener('live:chat-row', this.onRow);
        this.element.removeEventListener('click', this.onClick);
        clearTimeout(this.rowsTimer);
        this.unguard?.();
    }

    pane() {
        return this.element.querySelector('turbo-frame#chat-screen');
    }

    // ------------------------------------------------------------ фреймы чатов

    // Нажали строку на ПК: уходящий чат — в память таким, какой он сейчас (дочитанные сообщения, место ленты — метка
    // `data-from-bottom`), запомненный новый — на экран, как только Turbo пошёл за настоящим (`put`).
    click(e) {
        const link = e.target.closest?.('a.chat-row[data-turbo-frame="chat-screen"]');
        const pane = this.pane();
        if (!link || !pane || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const key = keyOf(link.href);
        if (key === this.shown) return;
        if (pane.querySelector('.chat-page')) remember(this.shown, pane.innerHTML);
        this.placed = null;
        const html = recalled(key);
        this.element.querySelectorAll('a.chat-row[aria-current]').forEach((a) => a.removeAttribute('aria-current'));
        link.setAttribute('aria-current', 'true');
        link.querySelector('.badge')?.remove();
        link.querySelector('.font-medium')?.classList.remove('font-medium');
        this.pending = html ? { key, html } : null;
    }

    // Запомненный встаёт, когда Turbo уже снял снимок уходящего чата для «Назад» (он снимает фрейм при нажатии, после
    // нашего `click`) и отправил запрос за настоящим, — в том же такте, до отрисовки.
    put(e) {
        const pane = this.pane();
        const want = this.pending;
        if (!want || e.target !== pane || keyOf(e.detail.url) !== want.key) return;
        this.pending = null;
        pane.innerHTML = want.html;
        this.placed = want.key;
        this.shown = want.key;
    }

    // Пришёл настоящий фрейм. Свежий — в память; на месте запомненного того же чата — морфом: лента и поле не
    // пересоздаются, набранное не стирается, лента остаётся на том же расстоянии от низа.
    render(e) {
        const pane = e.target;
        if (pane.id !== 'chat-screen' || !this.element.contains(pane)) return;
        const next = e.detail.newFrame;
        const key = pane.src ? keyOf(pane.src) : null;
        if (key && next) remember(key, next.innerHTML);
        if (key) this.shown = key;
        if (!key || this.placed !== key) { this.placed = null; return; }
        this.placed = null;
        e.detail.render = (current, fresh) => {
            const list = current.querySelector('[data-chat-target~="list"]');
            const fromBottom = list ? list.scrollHeight - list.scrollTop - list.clientHeight : 0;
            this.unguard = onMorphElement((m) => {
                const el = m.target;
                // Поле ввода с набранным и выбранные файлы — как есть.
                if (el.matches?.('textarea, input[type="file"]') && (el.value || el === document.activeElement)) m.preventDefault();
                if (el.matches?.('[data-chat-target~="previews"]') && el.childElementCount) m.preventDefault();
            });
            try { Turbo.morphChildren(current, fresh); } finally { this.unguard(); this.unguard = null; }
            const after = current.querySelector('[data-chat-target~="list"]');
            if (after) after.scrollTop = after.scrollHeight - after.clientHeight - fromBottom;
        };
    }

    // ------------------------------------------------------------ строки списка

    queue(id) {
        if (!id || !this.rowsValue) return;
        (this.due ??= new Set()).add(Number(id));
        clearTimeout(this.rowsTimer);
        this.rowsTimer = setTimeout(() => this.rows(), 150);
    }

    // Идёт поиск или не первая страница — строки не трогаем: там свой порядок, вернутся к списку — он свежий. Поле поиска
    // колонки открыто всегда (`data-searching` стоит и без запроса) — ищут, когда в нём что-то вписано.
    searching() {
        const params = new URLSearchParams(location.search);
        return !!(params.get('q') || Number(params.get('page') || 1) > 1 || this.element.querySelector('.chat-list-head input[name="q"]')?.value.trim());
    }

    async rows() {
        const ids = [...(this.due ?? [])];
        this.due = null;
        const lazy = this.element.querySelector('turbo-frame#chat-rows');
        // Ленивый список ещё не грузился (телефон, колонка скрыта) — придёт свежим сам.
        if (!ids.length || (lazy && !lazy.hasAttribute('complete')) || this.searching()) return;
        if (!this.element.querySelector('.chat-rows-list')) {
            // Пустой список («Чатов нет») — строку некуда ставить: колонку целиком.
            if (this.element.querySelector('#chat-rows-body')) lazy ? lazy.reload() : refreshPage();
            return;
        }
        const r = await request(`${this.rowsValue}?ids=${ids.join(',')}`, { accept: 'text/html', quiet: true });
        if (!r?.ok) return;
        const box = document.createElement('template');
        box.innerHTML = await r.text();
        const list = this.element.querySelector('.chat-rows-list');
        if (!list || this.searching()) return;
        for (const id of ids) this.place(list, id, box.content.querySelector(`a.chat-row[data-chat-row="${id}"]`));
        this.apply();
        this.mark();
    }

    // Строка встаёт перед первой, что ниже её по порядку; ниже всех — в конец, если дальше страниц нет (иначе её место
    // на следующей). Нет её в ответе — чата в списке больше нет. Открытый чат читается тут же — непрочитанным его не
    // поднимаем (иначе строка прыгала бы вверх и обратно до отметки «прочитано»).
    place(list, id, row) {
        const old = list.querySelector(`a.chat-row[data-chat-row="${id}"]`);
        if (!row) { old?.remove(); return; }
        if (new URL(row.getAttribute('href'), location.href).pathname === location.pathname) row.dataset.order = `0${row.dataset.order.slice(1)}`;
        const order = row.dataset.order;
        const all = [...list.querySelectorAll('a.chat-row[data-chat-row]')];
        const rows = all.filter((a) => a !== old);
        const before = rows.find((a) => (a.dataset.order || '') < order);
        if (!before && list.dataset.more === '1') { old?.remove(); return; }
        // Место то же — морфом (наведение и выделение не мигают), иначе — переносом.
        if (old && all.indexOf(old) === (before ? rows.indexOf(before) : rows.length)) {
            Turbo.morphElements(old, row);
            return;
        }
        old?.remove();
        if (before) before.before(row);
        else if (rows.length) rows.at(-1).after(row);
        // Строк чатов нет — первой (у сайта ниже может стоять строка «Администрации» без обращения).
        else list.prepend(row);
    }
}
