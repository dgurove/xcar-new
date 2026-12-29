import { Controller } from '@hotwired/stimulus';
import { openLightbox } from '../../lightbox';
import { DEAL_BUTTON, closeDealMenu, dealMenu, fileToDeal, openDeal } from '../../lib/deal-menu';
import { badges, liveOpen } from '../../live';
import { copyText } from '../../lib/clipboard';
import { clipboardFiles, clipboardHasText } from '../../lib/clipboard-files';
import { post, request } from '../../lib/http';
import { shrink } from '../../lib/image';
import { scrollBehavior } from '../../lib/motion';
import { closeSheet, openSheet, outside } from '../../sheet';
import { icon } from '../../lib/icon';

// Чат по офферу. Лента дополняется фрагментами «всё после N», где N —
// последний номер на экране: догон после обрыва идемпотентен; старое
// подгружается «до N» сверху. По каналу приходят только события
// {chat, seq}, текст всегда берётся с сервера. Своё меню у пузыря
// (долгое нажатие, правая кнопка, свайп вправо): ответить, скопировать,
// изменить, удалить; чип над полем держит ответ или правку. Фото — превью
// до отправки, вставка из буфера и drop; просмотр — lightbox.js, как везде.

export default class extends Controller {
    static targets = ['list', 'form', 'input', 'files', 'submit', 'state', 'stateIcon', 'stateName', 'stateText', 'previews', 'menu', 'ownItem', 'copyItem', 'editItem', 'removeItem', 'more', 'step', 'docAsk'];
    static values = { url: String, open: String, id: Number, last: Number, readonly: Boolean };

    connect() {
        this.picked = [];
        this.mode = null; // {kind: 'reply'|'edit', seq}
        this.onVisible = () => document.visibilityState === 'visible' && this.fetch();
        this.onOpen = () => setTimeout(() => { this.lines(); this.fetch(); }, 50);
        this.onOnline = () => this.retryFailed();
        document.addEventListener('visibilitychange', this.onVisible);
        window.addEventListener('chat:open', this.onOpen);
        window.addEventListener('online', this.onOnline);
        // Раз в 20 секунд: без живого канала — страховка догоном; лента на экране — ещё и отметка «чат открыт»
        // (Chats\Presence живёт 45 с): иначе через минуту сообщения в открытый чат шли бы в ленту уведомлений и пушем.
        this.timer = setInterval(() => { if (!document.hidden && (!liveOpen() || this.visible())) this.fetch(); }, 20000);
        this.watchTop();
        // Фото в ленте приходят позже текста и раздвигают её: стояли внизу — остаёмся внизу (у WebKit нет привязки
        // прокрутки, overflow-anchor), иначе последнее сообщение уезжало под поле ввода.
        this.pinned = true;
        // Где стояла лента — меткой на ней самой: её уносит снимок страницы, и возврат в чат табом «Чаты» встаёт туда же
        // (18.11.2026; свежая страница метки не несёт — открывается на первом непрочитанном или внизу).
        this.onListScroll = () => {
            this.pinned = this.atBottom();
            this.placeDays();
            clearTimeout(this.placeTimer);
            this.placeTimer = setTimeout(() => { const l = this.listTarget; l.dataset.fromBottom = String(Math.max(0, Math.round(l.scrollHeight - l.scrollTop - l.clientHeight))); }, 150);
        };
        this.onMediaLoad = (e) => { if (e.target.tagName === 'IMG' && this.pinned) this.listTarget.scrollTop = this.listTarget.scrollHeight; };
        this.listTarget.addEventListener('scroll', this.onListScroll, { passive: true });
        this.listTarget.addEventListener('load', this.onMediaLoad, true);
        this.lines();
        const kept = this.listTarget.dataset.fromBottom;
        if (kept !== undefined) this.listTarget.scrollTop = this.listTarget.scrollHeight - this.listTarget.clientHeight - Number(kept);
        else this.scroll(this.listTarget.querySelector('#chat-new'));
        this.pinned = this.atBottom();
        this.placeDays();
        this.status = document.querySelector('[data-chat-status]');
        // Экран чата: строка ввода парит над лентой (16.12.2026) — запас ленты снизу её высотой (растёт поле, чип ответа, превью);
        // стояли внизу — остаёмся внизу.
        const bar = this.element.classList.contains('chat-screen') ? this.element.querySelector(':scope > .chat-bar') : null;
        if (bar && 'ResizeObserver' in window) {
            this.barObserver = new ResizeObserver(([entry]) => {
                const h = Math.round(entry.borderBoxSize?.[0]?.blockSize ?? bar.offsetHeight);
                if (!h || h === this.barH) return;
                this.barH = h;
                const keep = this.pinned;
                this.element.style.setProperty('--chat-bar-h', `${h}px`);
                if (keep) this.listTarget.scrollTop = this.listTarget.scrollHeight;
            });
            this.barObserver.observe(bar);
        }
        // Шторка чата на ПК грузится лениво: chat:open уходил раньше, чем контроллер подключился, и чат не читался.
        if (this.visible()) this.fetch(true);
    }

    disconnect() {
        this.closeMenu();
        document.removeEventListener('visibilitychange', this.onVisible);
        window.removeEventListener('chat:open', this.onOpen);
        window.removeEventListener('online', this.onOnline);
        clearInterval(this.timer);
        clearTimeout(this.typingTimer);
        clearTimeout(this.placeTimer);
        this.listTarget.removeEventListener('scroll', this.onListScroll);
        this.listTarget.removeEventListener('load', this.onMediaLoad, true);
        this.topWatcher?.disconnect();
        this.barObserver?.disconnect();
        this.viewer?.destroy();
        this.viewer = null;
        this.picked.forEach((p) => URL.revokeObjectURL(p.url));
    }

    // ------------------------------------------------------------ live

    live(event) {
        const d = event.detail;
        if (d?.chat !== this.idValue) return;
        // Лента этого чата на экране — тост не нужен (live.js смотрит на флаг).
        if (this.visible()) d.handled = true;
        if (d.seq > this.lastValue) this.fetch();
    }

    edited(event) {
        const d = event.detail;
        if (d?.chat !== this.idValue || !this.urlValue) return;
        this.refetch(d.seq);
    }

    read(event) {
        const d = event.detail;
        if (d?.chat !== this.idValue) return;
        this.listTarget.querySelectorAll('.msg.is-mine:not(.is-read)').forEach((el) => Number(el.dataset.seq) <= d.seq && el.classList.add('is-read'));
    }

    typing(event) {
        if (event.detail?.chat !== this.idValue || !this.status) return;
        this.status.dataset.seen ??= this.status.textContent;
        this.status.innerHTML = 'печатает<span class="typing-dots"><i></i><i></i><i></i></span>';
        clearTimeout(this.typingTimer);
        this.typingTimer = setTimeout(() => { this.status.textContent = this.status.dataset.seen; }, 4000);
    }

    // Лента видна — значит прочитано; в закрытой шторке догоняем молча, бейдж остаётся.
    visible() {
        return document.visibilityState === 'visible' && (this.element.checkVisibility?.() ?? true);
    }

    // Прочитали новое (или открыли) — значки перечитываются после отметки: посчитанные хабом раньше неё показали бы +1.
    async fetch(opened = false) {
        if (!this.urlValue || this.fetching) return;
        this.fetching = true;
        const read = this.visible();
        // Дочитка в фоне (возврат на вкладку, событие хаба, раз в 20 с) — без тоста.
        try {
            const r = await request(`${this.urlValue}?after=${this.lastValue}&read=${read ? 1 : 0}`, { accept: 'text/html', quiet: true });
            if (r && this.append(await r.text()) + opened > 0 && read) badges();
        } catch {} finally { this.fetching = false; }
    }

    async refetch(seq) {
        const r = await request(`${this.urlValue}/${seq}`, { accept: 'text/html', quiet: true, statuses: [404] });
        // Сообщения больше нет (стёртый автоответ) — пузырь уходит.
        if (r?.status === 404) this.listTarget.querySelector(`.msg[data-seq="${seq}"]`)?.remove();
        if (!r?.ok) return;
        const box = document.createElement('div');
        box.innerHTML = await r.text();
        const fresh = box.querySelector('.msg');
        const old = this.listTarget.querySelector(`.msg[data-seq="${seq}"]`);
        if (!fresh || !old) return;
        // Склейка и день — от соседей, а не от одиночного ответа.
        fresh.classList.toggle('is-cont', old.classList.contains('is-cont'));
        fresh.classList.toggle('is-end', old.classList.contains('is-end'));
        if (fresh.classList.contains('is-cont')) fresh.querySelector('.msg-author')?.remove();
        old.replaceWith(fresh);
        this.lines();
    }

    append(html) {
        const box = document.createElement('div');
        box.innerHTML = html;
        // Первое сообщение завело чат: приветствие-заглушка уходит, лента дальше живёт по seq. Пустой догон её не трогает.
        if (!this.lastValue && box.querySelector('[data-seq]')) this.listTarget.replaceChildren();
        const atBottom = this.atBottom();
        let mine = false;
        let added = 0;
        for (const el of [...box.children]) {
            if (el.classList.contains('chat-day')) {
                if (this.lastDay() !== el.dataset.day) this.listTarget.append(el);
                continue;
            }
            const seq = Number(el.dataset.seq);
            if (!seq || seq <= this.lastValue) continue;
            this.listTarget.querySelector('[data-pending]')?.remove();
            this.glue(el);
            this.listTarget.append(el);
            this.lastValue = seq;
            added++;
            if (el.classList.contains('is-mine')) mine = true;
        }
        if (!added) return 0;
        this.lines();
        // Вниз — если и так были внизу или это своё; иначе читающего не дёргать, показать «↓».
        if (atBottom || mine) this.scroll();
        else this.unseen(1);

        return added;
    }

    // Подряд идущее того же автора в пять минут — без имени, ближе к предыдущему.
    glue(el) {
        const prev = this.lastMessage();
        if (!prev || prev.dataset.author !== el.dataset.author || prev.dataset.day !== el.dataset.day || el.classList.contains('is-system') || prev.classList.contains('is-system')) return;
        const t = (m) => m.querySelector('.msg-meta .nums')?.textContent || '';
        const [ph, pm] = t(prev).split(':').map(Number), [h, m] = t(el).split(':').map(Number);
        // Склеилось — хвостик остаётся только у нового, последнего в группе (`is-end`, как в Telegram).
        if (Math.abs(h * 60 + m - (ph * 60 + pm)) < 5) { el.classList.add('is-cont'); el.querySelector('.msg-author')?.remove(); prev.classList.remove('is-end'); }
    }

    // Пальцем «⌄» стоит всегда: у пузыря в одну строку он лёг бы на время — время левее (`is-line`). Высоты читаются разом.
    lines() {
        if (!matchMedia('(pointer: coarse)').matches) return;
        const all = [...this.listTarget.querySelectorAll('.msg:not(.has-photo) > .msg-bubble.has-more')], h = all.map((b) => b.offsetHeight);
        all.forEach((b, i) => b.classList.toggle('is-line', h[i] > 0 && h[i] < 44));
    }

    lastMessage() {
        const all = this.listTarget.querySelectorAll('.msg:not([data-pending])');
        return all[all.length - 1] || null;
    }

    lastDay() {
        const days = this.listTarget.querySelectorAll('[data-day]');
        return days[days.length - 1]?.dataset.day || '';
    }

    // ------------------------------------------------------------ старое сверху

    watchTop() {
        this.topWatcher?.disconnect();
        if (!this.hasMoreTarget) return;
        this.topWatcher = new IntersectionObserver((entries) => entries.some((e) => e.isIntersecting) && this.older(), { root: this.listTarget, rootMargin: '200px 0px 0px' });
        this.topWatcher.observe(this.moreTarget);
    }

    async older() {
        if (!this.hasMoreTarget || this.loadingOlder) return;
        this.loadingOlder = true;
        const sentinel = this.moreTarget, before = Number(sentinel.dataset.seq);
        try {
            // Подгрузка при прокрутке вверх: не вышло — попробуется на следующей, без тоста.
            const r = await request(`${this.urlValue}?before=${before}`, { accept: 'text/html', quiet: true });
            if (!r) return;
            const box = document.createElement('div');
            box.innerHTML = await r.text();
            const list = this.listTarget, keep = list.scrollHeight - list.scrollTop;
            const first = sentinel.nextElementSibling;
            // Разделитель дня у бывшего первого сообщения — лишний, если старые того же дня.
            const days = [...box.querySelectorAll('.chat-day')];
            if (first?.classList.contains('chat-day') && days.length && days[days.length - 1].dataset.day === first.dataset.day) first.remove();
            sentinel.replaceWith(...box.children);
            this.lines();
            list.scrollTop = list.scrollHeight - keep;
            this.watchTop();
        } finally { this.loadingOlder = false; }
    }

    // ------------------------------------------------------------ прокрутка

    // Дата дня прилипает под шапкой; доехала следующая — прежняя уходит, иначе все даты лежат стопкой. Место следующей — по
    // сообщению под ней: у самой прилипшей Safari на прокрутке отдаёт прежнее.
    placeDays() {
        const list = this.listTarget, days = [...list.querySelectorAll('.chat-day')];
        if (!days.length) return;
        const line = list.getBoundingClientRect().top + parseFloat(getComputedStyle(list).paddingTop) + parseFloat(getComputedStyle(days[0]).top);
        const tops = days.map((d) => (d.nextElementSibling?.getBoundingClientRect().top ?? Infinity) - d.offsetHeight);
        days.forEach((d, i) => d.classList.toggle('is-past', tops[i + 1] < line + d.offsetHeight));
    }

    atBottom() {
        const l = this.listTarget;
        return l.scrollHeight - l.scrollTop - l.clientHeight < 80;
    }

    scroll(to = null) {
        if (to) to.scrollIntoView({ block: 'start' });
        else this.listTarget.scrollTop = this.listTarget.scrollHeight;
        this.unseen(0);
    }

    scrolled() {
        if (this.atBottom()) this.unseen(0);
    }

    unseen(add) {
        let pill = this.element.querySelector('.chat-down');
        if (!add) { pill?.remove(); return; }
        if (!pill) {
            pill = document.createElement('button');
            pill.type = 'button';
            pill.className = 'chat-down';
            pill.dataset.count = '0';
            pill.addEventListener('click', () => this.scroll());
            this.listTarget.after(pill);
        }
        pill.dataset.count = String(Number(pill.dataset.count) + add);
        pill.innerHTML = `${icon('down', 'chat-down-i')}<span class="nums">${pill.dataset.count}</span>`;
    }

    // К сообщению, на которое отвечали: подсветка на секунду.
    jump(event) {
        const el = this.listTarget.querySelector(`.msg[data-seq="${event.currentTarget.dataset.seq}"]`);
        if (!el) return;
        el.scrollIntoView({ block: 'center', behavior: scrollBehavior() });
        el.classList.add('is-flash');
        setTimeout(() => el.classList.remove('is-flash'), 1200);
    }

    // ------------------------------------------------------------ меню пузыря

    // Долгое нажатие и свайп — только пальцем: мышь открывает меню правой кнопкой (contextmenu),
    // а выделение текста и уход курсора с пузыря ничего не показывают.
    press(event) {
        if (event.pointerType === 'mouse') return;
        const el = event.currentTarget;
        this.pressed = { el, x: event.clientX, y: event.clientY, moved: false };
        clearTimeout(this.pressTimer);
        this.pressTimer = setTimeout(() => { if (this.pressed?.el === el && !this.pressed.moved) this.open(el, this.pressed.x, this.pressed.y); }, 500);
    }

    drag(event) {
        const p = this.pressed;
        if (!p || p.el !== event.currentTarget) return;
        const dx = event.clientX - p.x, dy = event.clientY - p.y;
        if (Math.abs(dy) > 12) { p.moved = true; this.slide(p.el, 0); return; }
        if (dx > 8) { p.moved = true; p.swipe = dx; this.slide(p.el, Math.min(dx, 72)); }
    }

    release(event) {
        clearTimeout(this.pressTimer);
        const p = this.pressed;
        if (!p) return;
        this.pressed = null;
        this.slide(p.el, 0);
        if (p.swipe > 40 && event.type === 'pointerup') this.setMode('reply', p.el);
    }

    slide(el, px) {
        el.style.translate = px ? `${px}px 0` : '';
    }

    menu(event) {
        this.open(event.currentTarget, event.clientX, event.clientY);
    }

    // Кружок «⌄» в углу пузыря (ПК — на наведении, телефон — всегда): меню — под ним, у края пузыря.
    more(event) {
        event.stopPropagation();
        const btn = event.currentTarget, r = btn.getBoundingClientRect();
        this.open(btn.closest('.msg'), r.left, r.bottom + 4);
    }

    open(el, x, y) {
        if (this.readonlyValue || !this.hasMenuTarget) return;
        // Долгое нажатие и contextmenu на Android приходят вместе: второй раз меню не открывается заново.
        if (this.active === el && this.menuTarget.matches(':popover-open')) return;
        clearTimeout(this.pressTimer);
        this.pressed = null;
        this.active = el;
        const own = el.hasAttribute('data-own');
        const text = el.querySelector('.msg-bubble')?.dataset.text;
        this.ownItemTargets.forEach((b) => { b.hidden = !own; });
        // Удалить: своё — «Удалить», чужое (админ в чате площадки, `data-del`) — «Удалить у всех»: у собеседника исчезнет бесследно.
        if (this.hasRemoveItemTarget) {
            const del = el.hasAttribute('data-del');
            this.removeItemTarget.hidden = !del;
            this.removeItemTarget.dataset.label = own ? 'Удалить' : 'Удалить у всех';
            this.removeItemTarget.lastElementChild.textContent = this.removeItemTarget.dataset.label;
        }
        // Изменить — только текст: у сообщения из одних фото править нечего.
        this.editItemTarget.hidden = !own || !text;
        this.copyItemTarget.hidden = !text;
        const menu = this.menuTarget;
        this.closeMenu();
        menu.showPopover();
        const w = document.documentElement.clientWidth, h = innerHeight;
        menu.style.left = `${Math.max(8, Math.min(x, w - menu.offsetWidth - 8))}px`;
        menu.style.top = `${Math.max(8, Math.min(y, h - menu.offsetHeight - 8))}px`;
        navigator.vibrate?.(10);
        // Меню ручное (`popover="manual"`, 11.12.2026, владелец: «зажимаешь — меню появляется, убираешь палец — уходит, нажать
        // невозможно»): само закрывалось браузером на отпущенный палец. Закрывает новое касание мимо меню, Escape, прокрутка ленты.
        this.onOutside = (e) => { if (!menu.contains(e.target)) this.closeMenu(); };
        this.onEscape = (e) => { if (e.key === 'Escape') this.closeMenu(); };
        this.onMenuScroll = () => this.closeMenu();
        setTimeout(() => {
            if (!menu.matches(':popover-open')) return;
            document.addEventListener('pointerdown', this.onOutside, true);
            document.addEventListener('keydown', this.onEscape);
            this.listTarget.addEventListener('scroll', this.onMenuScroll, { passive: true });
        }, 0);
    }

    closeMenu() {
        document.removeEventListener('pointerdown', this.onOutside, true);
        document.removeEventListener('keydown', this.onEscape);
        if (this.onMenuScroll) this.listTarget.removeEventListener('scroll', this.onMenuScroll);
        if (this.hasMenuTarget && this.menuTarget.matches(':popover-open')) this.menuTarget.hidePopover();
    }

    reply() {
        this.closeMenu();
        this.setMode('reply', this.active);
    }

    copy() {
        this.closeMenu();
        copyText(this.active?.querySelector('.msg-bubble')?.dataset.text || '', 'Текст в буфере');
    }

    startEdit() {
        this.closeMenu();
        this.setMode('edit', this.active);
    }

    // Удаление — с подтверждением в самом пункте: первый тап переименовывает его, второй удаляет.
    async remove(event) {
        const item = event.currentTarget, label = item.lastElementChild, base = item.dataset.label || 'Удалить';
        if (!item.dataset.sure) {
            item.dataset.sure = '1';
            label.textContent = 'Точно удалить';
            clearTimeout(item.sureTimer);
            item.sureTimer = setTimeout(() => { delete item.dataset.sure; label.textContent = base; }, 3000);
            return;
        }
        clearTimeout(item.sureTimer);
        delete item.dataset.sure;
        label.textContent = base;
        this.closeMenu();
        const seq = this.active?.dataset.seq;
        if (!seq) return;
        // Нет связи или сбой — тост от request, пузырь остаётся как был.
        const r = await request(`${this.urlValue}/${seq}`, { method: 'DELETE', accept: 'text/html' });
        if (r) this.swap(seq, await r.text());
    }

    swap(seq, html) {
        const box = document.createElement('div');
        box.innerHTML = html;
        const fresh = box.querySelector('.msg'), old = this.listTarget.querySelector(`.msg[data-seq="${seq}"]`);
        // Пустой ответ — пузыря у читающего больше нет (удалённое собеседнику не показывается, 17.11.2026).
        if (old && !fresh && !html.trim()) { old.remove(); return; }
        if (!fresh || !old) return;
        fresh.classList.toggle('is-cont', old.classList.contains('is-cont'));
        fresh.classList.toggle('is-end', old.classList.contains('is-end'));
        if (fresh.classList.contains('is-cont')) fresh.querySelector('.msg-author')?.remove();
        old.replaceWith(fresh);
        this.lines();
    }

    // ------------------------------------------------------------ чип над полем

    setMode(kind, el) {
        if (!el || !this.hasStateTarget) return;
        const bubble = el.querySelector('.msg-bubble');
        const head = this.element.closest('.chat-page')?.querySelector('.chat-head .font-medium')?.textContent || '';
        const name = el.querySelector('.msg-author')?.textContent || (el.classList.contains('is-mine') ? 'Вы' : head);
        this.mode = { kind, seq: Number(el.dataset.seq), text: bubble?.dataset.text || '' };
        this.stateTarget.hidden = false;
        this.stateIconTarget.innerHTML = kind === 'edit'
            ? '<path d="M4 20h4l10.5-10.5a2 2 0 0 0-4-4L4 16v4Zm9.5-13.5 4 4"/>'
            : '<path d="m9 17-5-5 5-5m-5 5h11a4 4 0 0 1 4 4v2"/>';
        this.stateNameTarget.textContent = kind === 'edit' ? 'Изменение' : name;
        this.stateTextTarget.textContent = this.mode.text || (el.querySelector('.msg-photos') ? 'Фото' : el.querySelector('.msg-file')?.textContent || '');
        if (kind === 'edit') { this.inputTarget.value = this.mode.text; this.grow(); }
        this.inputTarget.focus();
    }

    cancel() {
        if (this.mode?.kind === 'edit') { this.inputTarget.value = ''; this.grow(); }
        this.mode = null;
        if (this.hasStateTarget) this.stateTarget.hidden = true;
    }

    keydown(event) {
        if (event.key === 'Escape' && this.mode) { event.preventDefault(); this.cancel(); return; }
        if (event.key === 'Enter' && !event.shiftKey && !('ontouchstart' in window)) {
            event.preventDefault();
            this.formTarget.requestSubmit();
        }
    }

    // Поле растёт до пяти строк за текстом.
    grow() {
        const i = this.inputTarget;
        i.style.height = 'auto';
        i.style.height = `${Math.min(i.scrollHeight, 140)}px`;
        // «Отправить» бледная, пока слать нечего.
        if (this.hasSubmitTarget) this.submitTarget.classList.toggle('is-empty', !i.value.trim() && this.picked.length === 0);
    }

    // «Печатает…» — другой стороне, не чаще раза в три секунды.
    typed() {
        this.grow();
        if (!this.urlValue || !this.inputTarget.value || this.typingSent > Date.now() - 3000) return;
        this.typingSent = Date.now();
        post(`${this.urlValue.replace(/\/messages$/, '')}/typing`, undefined, { accept: 'text/html', quiet: true });
    }

    // ------------------------------------------------------------ файлы

    pick() {
        this.filesTarget.click();
    }

    filesPicked() {
        this.add([...this.filesTarget.files]);
        this.filesTarget.value = '';
    }

    // ⌘V с фото или файлом — во вложения (`clipboardFiles`: и из `items`, как кладёт Safari); с простым текстом — текстом
    // (ячейки Excel несут ещё и картинку — человеку нужен текст).
    paste(event) {
        const files = clipboardFiles(event);
        if (files.length && !clipboardHasText(event)) { event.preventDefault(); this.add(files); }
    }

    over(event) {
        event.dataTransfer.dropEffect = 'copy';
    }

    drop(event) {
        if (this.readonlyValue) return;
        this.add([...(event.dataTransfer?.files || [])]);
    }

    add(files) {
        const fresh = [];
        for (const f of files) {
            if (this.picked.length >= 10) break;
            const p = { file: f, url: f.type.startsWith('image/') ? URL.createObjectURL(f) : null };
            this.picked.push(p);
            fresh.push(p);
        }
        this.sniff(fresh);
        this.previews();
    }

    // Паспорт ли это (15.12.2026, `Chats\Actions\SniffPassport`): проверка — сразу при выборе фото, пока менеджер пишет и жмёт
    // «Вы уверены?». Только где окно есть (держатель чата идущей сделки). Пачки — по очереди: на сервере одна проверка разом.
    sniff(items) {
        if (!this.hasDocAskTarget || !this.urlValue) return;
        const docs = items.filter((p) => (p.file.type.startsWith('image/') && p.file.type !== 'image/gif') || p.file.type === 'application/pdf').slice(0, 4);
        if (!docs.length) return;
        const check = { done: false, yes: false };
        const url = this.urlValue.replace(/\/messages$/, '/sniff');
        this.sniffLine = (this.sniffLine ?? Promise.resolve()).then(async () => {
            try {
                const form = new FormData();
                (await Promise.all(docs.map((p) => shrink(p.file)))).forEach((f) => form.append('files[]', f));
                const r = await post(url, form, { quiet: true });
                check.yes = !!(r && (await r.json().catch(() => ({}))).passport);
            } catch {
                check.yes = false;
            } finally {
                check.done = true;
            }
        });
        check.promise = this.sniffLine;
        docs.forEach((p) => { p.sniff = check; });
    }

    // 'yes' — хоть одно фото паспорт; 'no' — все проверки дали «нет» (или их не было); 'wait' — ещё идут.
    sniffState() {
        const checks = [...new Set(this.picked.map((p) => p.sniff).filter(Boolean))];
        if (checks.some((c) => c.done && c.yes)) return 'yes';
        return checks.every((c) => c.done) ? 'no' : 'wait';
    }

    // Ждать ответа не дольше ms: true — паспорт.
    async sniffWait(ms) {
        const end = Date.now() + ms;
        for (;;) {
            const state = this.sniffState();
            if (state !== 'wait') return state === 'yes';
            const left = end - Date.now();
            if (left <= 0) return false;
            const open = [...new Set(this.picked.map((p) => p.sniff).filter((c) => c && !c.done))].map((c) => c.promise);
            await Promise.race([Promise.any(open).catch(() => {}), new Promise((r) => setTimeout(r, Math.min(left, 500)))]);
        }
    }

    dropFile(event) {
        const i = Number(event.currentTarget.dataset.index);
        const [gone] = this.picked.splice(i, 1);
        if (gone?.url) URL.revokeObjectURL(gone.url);
        this.previews();
    }

    previews() {
        if (!this.hasPreviewsTarget) return;
        const box = this.previewsTarget;
        box.replaceChildren();
        box.hidden = this.picked.length === 0;
        this.grow();
        this.picked.forEach((p, i) => {
            const item = document.createElement('div');
            item.className = 'chat-preview';
            if (p.url) { const img = new Image(); img.src = p.url; img.alt = ''; item.append(img); }
            else { item.classList.add('is-file'); item.textContent = p.file.name; }
            const x = document.createElement('button');
            x.type = 'button';
            x.className = 'chat-preview-x';
            x.setAttribute('aria-label', 'Убрать');
            x.dataset.index = String(i);
            x.innerHTML = icon('remove', '', 'bold');
            x.addEventListener('click', (e) => this.dropFile(e));
            item.append(x);
            box.append(item);
        });
    }

    // Просмотр фото ленты во весь экран — по всем фото чата, начиная с нажатого. «Это… ⌄» сверху (10.12.2026, `FileToDeal`):
    // у фото, что можно положить в сделку (`data-deal` — идущая сделка чата, сотруднику любое, менеджеру своё), — меню видов.
    async view(event) {
        const images = [...this.listTarget.querySelectorAll('.msg-photos img')];
        const links = images.map((img) => img.closest('a'));
        const index = images.indexOf(event.currentTarget.querySelector('img'));
        const actions = links.some((a) => a?.hasAttribute('data-deal')) ? [{
            name: 'deal', order: 8, title: 'Положить в сделку', html: DEAL_BUTTON,
            shown: (i) => !!links[i]?.hasAttribute('data-deal'),
            run: (i, button) => dealMenu({ anchor: button, host: button.closest('dialog') ?? document.body, current: links[i]?.dataset.dealAs,
                onPick: (as) => this.toDeal(links[i], as) }),
        }] : [];
        this.viewer = await openLightbox({
            items: images.map((img) => ({ src: img.closest('a')?.href || img.src, el: img, thumb: img.dataset.thumb || img.src })),
            index: Math.max(0, index), download: true, actions,
            onChange: () => closeDealMenu(),
            onClose: () => { closeDealMenu(); this.viewer = null; },
        });
    }

    // Файл ленты — в сделку: пузырь перерисовывается с плашкой «Паспорт в сделке»; покупателя ещё нет (черновик) — просмотр
    // закрывается и открывается сделка со шторкой черновика.
    async toDeal(link, as) {
        if (!link) return;
        const done = await fileToDeal(link.getAttribute('href'), as);
        if (!done) return;
        link.dataset.dealAs = as;
        await this.reload(link.closest('.msg')?.dataset.seq);
        if (done.open) { this.viewer?.close?.(); openDeal(done.open); }
    }

    // Документ из шторки документов лёг в сделку (`docs_controller#deal`) — его пузырь заново, с «Договор в сделке».
    filed(event) {
        this.reload(event.target.closest('.msg')?.dataset.seq);
    }

    async reload(seq) {
        if (!seq) return;
        const r = await request(`${this.urlValue}/${seq}`, { accept: 'text/html', quiet: true });
        if (r?.ok) this.swap(seq, await r.text());
    }

    // ------------------------------------------------------------ отправка

    // Пузырь появляется в момент отправки; ответ сервера его заменяет, ошибка красит — тап повторяет.
    pending(text, files) {
        const el = document.createElement('div');
        el.className = 'msg is-mine is-pending is-end';
        el.dataset.pending = '1';
        // Пока не ушло — часики вместо галочек, как в Telegram.
        el.innerHTML = '<div class="msg-bubble"><div class="msg-text"></div><div class="msg-meta"><span class="nums"></span>' + icon('tick-wait', 'msg-clock') + '</div></div>';
        const photos = files.every((f) => f.type.startsWith('image/'));
        el.querySelector('.msg-text').textContent = text || (files.length ? `${photos ? 'Фото' : 'Файлов'}: ${files.length}` : '');
        el.querySelector('.msg-meta span').textContent = new Date().toLocaleTimeString('ru', { hour: '2-digit', minute: '2-digit' });
        this.listTarget.append(el);
        this.scroll();
        return el;
    }

    async send(event) {
        event?.preventDefault();
        if (this.asking) return;
        const text = this.inputTarget.value.trim();
        const files = this.picked.map((p) => p.file);
        if (!text && !files.length) return;
        // Менеджер в чате идущей сделки с фото или файлом (10.12.2026, `x-chat.doc-ask`): «Это точно не реквизиты?». Закрыл окно —
        // ничего не ушло, всё в поле; «Нет, пойду загружу в сделку» — файлы из поля прочь, открывается сделка; вид документа —
        // сообщение уходит, файлы ложатся в сделку (`as`); «Это другое» — как обычно.
        let as = '';
        if (files.length && this.hasDocAskTarget) {
            const answer = await this.askDoc();
            if (answer === null) return;
            if (answer === 'deal') {
                this.picked.forEach((p) => p.url && URL.revokeObjectURL(p.url));
                this.picked = [];
                this.previews();
                openDeal(this.docAskTarget.querySelector('a[href]')?.href);
                return;
            }
            as = answer;
        }
        const mode = this.mode;
        this.inputTarget.value = '';
        this.grow();
        this.formTarget.dispatchEvent(new CustomEvent('draft:clear'));
        this.picked.forEach((p) => p.url && URL.revokeObjectURL(p.url));
        this.picked = [];
        this.previews();
        this.cancel();
        this.inputTarget.focus();
        if (mode?.kind !== 'edit') { await this.deliver(text, files, mode?.seq, as); return; }
        // Правка меняет текст; приложенные при этом фото уходят следом отдельным сообщением.
        if (text) await this.saveEdit(mode.seq, text);
        if (files.length) await this.deliver('', files, null, as);
    }

    // Окно «Это точно не реквизиты?» → «Точно-точно?»: ответ — 'deal', вид документа, '' («Это другое») или null (закрыли).
    askDoc() {
        const d = this.docAskTarget;
        this.docAskPane('first');
        this.asking = true;
        return new Promise((resolve) => {
            this.docAnswer = (value) => { this.docAnswer = null; resolve(value); };
            d.addEventListener('close', () => { this.asking = false; this.docAnswer?.(null); }, { once: true });
            openSheet(d, { history: false });
        });
    }

    docAskAnswer(value) {
        this.docAnswer?.(value);
        closeSheet(this.docAskTarget);
    }

    docAskDeal(event) {
        event.preventDefault();
        this.docAskAnswer('deal');
    }

    docAskOther() {
        this.docAskPane('sure');
    }

    docAskPane(name) {
        this.docAskTarget.querySelectorAll('[data-pane]').forEach((pane) => { pane.hidden = pane.dataset.pane !== name; });
    }

    // «Это паспорт / договор…» — сразу; «Это другое» — сперва ответ проверки (`sniff`): паспорт — экран «Мы узнали паспорт» с
    // «Перейти в сделку»; ещё идёт — «Смотрим документ…» до 10 с; нет или не успели — в чат.
    async docAskPick(event) {
        const as = event.currentTarget.dataset.as || '';
        if (as || this.sniffState() === 'no') { this.docAskAnswer(as); return; }
        if (this.sniffState() === 'wait') {
            // Ожидание — своего окна: закрыли и открыли снова — ответ старого сюда не придёт.
            const mine = this.docAnswer;
            this.docAskLook();
            const yes = await this.sniffWait(10_000);
            if (!mine || this.docAnswer !== mine) return;
            if (!yes) { this.docAskAnswer(''); return; }
        }
        this.docAskPane('passport');
    }

    // Экран «Смотрим документ…»: первое присланное фото, по нему бежит полоса скана; фото нет (PDF) — значок документа.
    docAskLook() {
        const box = this.docAskTarget.querySelector('[data-doc-look]');
        box?.querySelector('.doc-look-img')?.remove();
        const photo = this.picked.find((p) => p.url && p.sniff);
        if (box && photo) {
            const img = document.createElement('img');
            img.className = 'doc-look-img';
            img.alt = '';
            img.src = photo.url;
            box.append(img);
        }
        this.docAskPane('looking');
    }

    docAskBackdrop(event) {
        if (outside(this.docAskTarget, event)) this.docAskAnswer(null);
    }

    docAskCancel(event) {
        event.preventDefault();
        this.docAskAnswer(null);
    }

    async saveEdit(seq, text) {
        const form = new FormData();
        form.append('text', text);
        form.append('_method', 'PATCH');
        // 422 — отказ словами сервера; нет связи и прочее — тост от post. Пузырь в любом случае остаётся как был.
        const r = await post(`${this.urlValue}/${seq}`, form, { accept: 'text/html', statuses: [422] });
        if (!r) return;
        if (r.ok) this.swap(seq, await r.text());
        else window.toast?.((await r.json().catch(() => ({}))).message || 'Не сохранилось', 'danger');
    }

    async deliver(text, files, replyTo = null, as = '') {
        this.listTarget.querySelector('[data-pending]')?.remove();
        const bubble = this.pending(text, files);
        const form = new FormData();
        form.append('text', text);
        form.append('after', this.lastValue);
        if (replyTo) form.append('reply_to', replyTo);
        if (as && files.length) form.append('as', as);
        // «С кнопками» (CRM): сообщение уходит с кнопками открытого шага менеджера, отметка — на одно сообщение.
        if (this.hasStepTarget && this.stepTarget.checked) {
            form.append('step', this.stepTarget.value);
            this.stepTarget.checked = false;
        }
        (await Promise.all(files.map((f) => shrink(f)))).forEach((f) => form.append('files[]', f));
        try {
            // Чата ещё нет — первое сообщение уходит на open, ответ приносит адрес ленты.
            // Неотправленное видно самим пузырём (повтор нажатием и с возвратом сети), поэтому без тоста.
            const r = await post(this.urlValue || this.openValue, form, { accept: 'text/html', quiet: true, statuses: [401, 419, 422] });
            if (!r) throw new Error('Не отправилось');
            if (!r.ok) {
                const d = await r.json().catch(() => ({}));
                throw new Error(d.message || (r.status === 401 || r.status === 419 ? 'Нужен вход заново' : 'Не отправилось'));
            }
            if (!this.urlValue) {
                this.urlValue = r.headers.get('X-Chat-Url') || '';
                this.idValue = Number(r.headers.get('X-Chat-Id') || 0);
                // Экран «написать» по ТС стал чатом — адрес теперь его, чтобы обновление и «назад» вели сюда же;
                // на широком экране страница перечитывается: слева должен появиться и сам чат.
                // Адрес раздела чатов сайта — `Chat::ROOT` (`/chats/offer/N`, `/chats/support` → `/chats/{id}`); личка
                // (`/chats/with/N`, в CRM `/work/chats/with/N`, 22.11.2026) — так же, со своим корнем.
                const m = this.idValue && this.element.closest('.chat-page') && location.pathname.match(/^(\/work)?\/chats\/(offer\/|support|with\/)/);
                if (m) {
                    const to = `${m[1] ?? ''}/chats/${this.idValue}`;
                    if (matchMedia('(min-width: 1024px)').matches) { window.Turbo.visit(to, { action: 'replace' }); return; }
                    window.Turbo.session.history.replace(new URL(to, location.href));
                }
            }
            this.append(await r.text());
            bubble.remove();
            // Вид документа из окна (`x-chat.doc-ask`): сообщение уже в ленте, файлы в сделку — вторым запросом (12.12.2026; договор
            // с проходом шага шёл до ответа секундами). Итог — тостом, отказ — словами сервера; покупателя ещё нет — сделка со
            // шторкой черновика; плашка «Паспорт в сделке» — перечитанным пузырём.
            const dealSeq = Number(r.headers.get('X-Chat-Deal') || 0);
            if (dealSeq && as) this.messageToDeal(dealSeq, as);
        } catch (e) {
            bubble.classList.add('is-failed');
            bubble.title = e.message;
            bubble.retry = () => { bubble.remove(); this.deliver(text, files, replyTo, as); };
            bubble.addEventListener('click', bubble.retry, { once: true });
        }
    }

    async messageToDeal(seq, as) {
        const done = await fileToDeal(`${this.urlValue}/${seq}`, as);
        if (!done) return;
        this.refetch(seq);
        if (done.open) openDeal(done.open);
    }

    // Сеть вернулась — неотправленное уходит само.
    retryFailed() {
        this.listTarget.querySelectorAll('[data-pending].is-failed').forEach((b) => b.retry?.());
    }
}
