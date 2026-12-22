import { Controller } from '@hotwired/stimulus';
import { reduce } from '../sheet';
import * as overlays from '../overlays';
import { keyboard } from '../keyboard';
import { canShareExt, known, saveFile, shareFile, warm } from '../docs/share';
import { fling } from '../lib/fling';
import { IOS } from '../lib/ios';
import { post } from '../lib/http';
import { pageEdges, scrollByY } from '../lib/scroller';
import { closeDealMenu, dealMenu, fileToDeal, openDeal } from '../lib/deal-menu';

// Шторка документов (x-ui.docs, одна на страницу в x-ui.shell): скан заявки, СТС, Excel, письмо, фото, акт —
// внутри интерфейса, а не в Quick Look, из которого установленное приложение на iPhone не выпускает.
// Не модальная: поля под ней заполняются, пока смотришь документ. Ссылка внутри модального окна (окно писем,
// шторка «Оплатить», «···» счёта, «Поделиться») открывает её модально поверх этого окна (`showModal` — верхний
// слой, живая), вкладки — документы того же окна; Esc и «Закрыть» закрывают сначала её.
// Телефон — лист снизу: высота тянется за шапку (точки 30/55/88 % экрана, ниже нижней — закрыть), страница
// получает отступ на его высоту, поле с фокусом выезжает над листом, с клавиатурой лист ужимается и потом
// возвращается. «Назад» закрывает лист, а не страницу: своя запись в истории, как у шторок (sheet.js) и фото.
// От 1024 — панель справа во всю высоту, ширина тянется за левый край, страница сдвигается.
// Открывает любая ссылка `a[data-doc]` (x-ui.doc) и любая ссылка на файл (`/files/{id}`,
// `…/mail/attachments/{id}`) без download; вкладки — все документы страницы по порядку, без повторов.
// Рисует ../docs/viewer.js (pdf.js, картинка, Excel и Word с сервера, свой HTML-документ, письмо, фото) —
// отдельным куском. Полоса — имя документа с расширением (длинное — многоточием посередине: «Длинное наз…ние.docx»);
// справа плашкой ✨, поворот (фото и сканы), «Поделиться» на телефоне (docs/share.js; HTML-документ — печать, в ней
// «Поделиться» системы), «Скачать» на Android и компьютере (на iPhone сохраняет сам лист), «Печать» на компьютере;
// закрыть — кружком. «Поделиться» нет у файла, который лист не возьмёт (Word и Excel на Android).
// Высота и ширина помнятся (localStorage); форма, отправленная при открытой шторке, вернётся на ту же
// страницу — шторка откроется снова на том же документе. `a[data-doc-auto]` открывается сам.
// «Это документ» — открытое фото из письма на самом деле документ (ПТС снят на столе, 07.11.2026): у машины страницы
// (`[data-car-doc]` — адрес `…/as-document`) оно читается как документ, его поля — вариантами в карточке; в разборе
// письма с читалкой «Завести» (`[data-scan-reader]`) — файл дописывается в её чтение, поля заполнятся по ходу.
const FILE = /^\/(?:files|(?:[\w-]+\/)*mail\/attachments)\/\d+\/?$/;
const ATTACHMENT = /\/mail\/attachments\/(\d+)\/?$/;
const SNAPS = [.3, .55, .88];
const wide = matchMedia('(min-width: 1024px)');
const coarse = matchMedia('(pointer: coarse)');
// Расширение, когда в имени его нет: тип известен, а имя — «Счёт поставщика».
const EXTS = { pdf: 'pdf', sheet: 'xlsx', word: 'docx', text: 'txt' };
const extOf = (name) => (name || '').match(/.\.(?=[a-z0-9]*[a-z])([a-z0-9]{1,5})$/i)?.[1]?.toLowerCase() || '';
const store = {
    get(k) { try { return localStorage.getItem(k); } catch { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch {} },
};
const html = document.documentElement;

export default class extends Controller {
    static targets = ['tabs', 'body', 'count', 'rotate', 'share', 'download', 'print', 'scan', 'name', 'deal'];

    connect() {
        this.items = [];
        this.token = 0;
        this.onClick = (e) => this.intercept(e);
        this.onFocus = (e) => this.focused(e);
        this.onSubmit = () => this.rememberOpen();
        // Уход со страницы (визит) закрывает шторку до снимка Turbo; снимок без визита — это «Назад» со шторки над
        // ней (запись страницы без ключа Turbo), шторка остаётся.
        this.onVisit = () => { this.leaving = true; };
        this.onLoad = () => { this.leaving = false; this.watchCard(); };
        this.onCache = () => { if (this.leaving) this.close(true); };
        this.onHostClose = () => { if (this.shown && this.host) this.close(true); };
        // «Подставить» в окне «Распознать» перечитывает страницу на месте (docs:keep перед этим) — тот же документ снова.
        this.onKeep = () => { this.kept = this.shown && !this.host && this.items[this.index] ? this.items[this.index].key : null; };
        this.onMorph = () => {
            const key = this.kept;
            this.kept = null;
            const a = key && this.links().find((l) => this.key(l) === key);
            if (a) this.open(a, { instant: true });
        };
        this.onViewport = () => this.fit();
        this.onWide = () => this.relayout();
        // Место имени меняют поворот экрана, ширина панели и набор кнопок.
        this.nameWatch = new ResizeObserver(() => this.fitName());
        this.nameWatch.observe(this.nameTarget);
        this.onMove = (e) => this.dragMove(e);
        this.onUp = (e) => this.dragEnd(e);
        this.kb = keyboard().open;
        this.onKeyboard = (e) => this.keyboard(e.detail);
        document.addEventListener('keyboard:change', this.onKeyboard);
        document.addEventListener('click', this.onClick);
        document.addEventListener('focusin', this.onFocus);
        document.addEventListener('turbo:submit-start', this.onSubmit);
        document.addEventListener('turbo:visit', this.onVisit);
        document.addEventListener('turbo:load', this.onLoad);
        document.addEventListener('turbo:before-cache', this.onCache);
        document.addEventListener('turbo:morph', this.onMorph);
        window.addEventListener('docs:keep', this.onKeep);
        addEventListener('resize', this.onViewport);
        wide.addEventListener('change', this.onWide);
        const start = () => { this.watchCard(); this.restore(); };
        document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start, { once: true }) : setTimeout(start);
    }

    disconnect() {
        document.removeEventListener('keyboard:change', this.onKeyboard);
        document.removeEventListener('click', this.onClick);
        document.removeEventListener('focusin', this.onFocus);
        document.removeEventListener('turbo:submit-start', this.onSubmit);
        document.removeEventListener('turbo:visit', this.onVisit);
        document.removeEventListener('turbo:load', this.onLoad);
        document.removeEventListener('turbo:before-cache', this.onCache);
        document.removeEventListener('turbo:morph', this.onMorph);
        window.removeEventListener('docs:keep', this.onKeep);
        removeEventListener('resize', this.onViewport);
        wide.removeEventListener('change', this.onWide);
        this.host?.removeEventListener('close', this.onHostClose);
        this.cardWatch?.disconnect();
        this.nameWatch.disconnect();
        clearTimeout(this.countTimer);
        this.view?.destroy();
        this.view = null;
        html.classList.remove('docs-open');
        html.style.removeProperty('--docs-h');
        html.style.removeProperty('--docs-w');
    }

    // После сохранения формы — тот же документ; иначе тот, что страница просит открыть сразу.
    restore() {
        let again = null;
        try {
            again = JSON.parse(sessionStorage.getItem('docs:again') || 'null');
            sessionStorage.removeItem('docs:again');
        } catch {}
        const links = this.links();
        if (again && again.path === location.pathname && Date.now() - again.at < 120000) {
            const a = links.find((l) => this.key(l) === again.key);
            if (a) { this.open(a, { instant: true }); return; }
        }
        const auto = links.find((l) => l.hasAttribute('data-doc-auto'));
        if (auto) this.open(auto, { auto: true });
    }

    rememberOpen() {
        if (!this.shown || this.host || !this.items[this.index]) return;
        try { sessionStorage.setItem('docs:again', JSON.stringify({ path: location.pathname, key: this.items[this.index].key, at: Date.now() })); } catch {}
    }

    get shown() { return this.element.open; }

    // Документы страницы (вне окон) или открытого модального окна, из которого открыли. Ссылка внутри `[data-docs-scope]`
    // (строка «Счетов и актов», 05.11.2026: файлы десятка документов на одной странице) — вкладки только этого места.
    links(host = this.host) {
        if (host) return [...host.querySelectorAll('a[data-doc]')].filter((a) => a.dataset.doc !== 'off');
        if (this.docScope?.isConnected) return [...this.docScope.querySelectorAll('a[data-doc]')].filter((a) => a.dataset.doc !== 'off');
        return [...document.querySelectorAll('a[data-doc]')].filter((a) => a.dataset.doc !== 'off' && !this.element.contains(a) && !a.closest('dialog'));
    }

    key(a) {
        if (a.dataset.doc === 'photos') return '#photos';
        // Файлы одного архива различаются только `?entry=N`, выгрузки одного адреса (Excel и PDF закупки) — `?format=`,
        // акт и приложение РГС — `?n=`.
        const url = new URL(a.href, location.href);
        const own = ['entry', 'format', 'n'].filter((k) => url.searchParams.has(k)).map((k) => `${k}=${url.searchParams.get(k)}`);
        return url.pathname + (own.length ? `?${own.join('&')}` : '');
    }

    item(a) {
        let photos = null;
        try { photos = a.dataset.docPhotos ? JSON.parse(a.dataset.docPhotos) : null; } catch {}
        return {
            key: this.key(a), url: a.href, type: a.dataset.doc || '', photos,
            name: a.dataset.docName || a.title || a.textContent.trim() || 'Файл', file: a.title || '', ext: a.dataset.docExt || extOf(a.title) || extOf(a.dataset.docName),
            src: a.dataset.docSrc || null, thread: a.dataset.docThread || null,
            // Файл чата сделки: «Это… ⌄» (`FileToDeal`), ссылка — чтобы перерисовать его пузырь.
            deal: 'docDeal' in a.dataset, link: a,
        };
    }

    intercept(e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest('a[href]');
        if (!a || a.hasAttribute('download') || a.dataset.doc === 'off' || this.element.contains(a)) return;
        const url = new URL(a.href, location.href);
        if (url.origin !== location.origin || !('doc' in a.dataset || FILE.test(url.pathname))) return;
        e.preventDefault();
        // Ссылка в модальном окне (окно писем, «Оплатить») — шторка модально поверх этого окна.
        this.open(a, { host: a.closest('dialog:modal') });
    }

    // auto — открылся сам (скан на разборе письма): не выше середины, чтобы поля под ним были видны.
    // host — модальное окно, из которого открыли: шторка над ним, вкладки — его документы.
    open(a, { instant = false, auto = false, host = null } = {}) {
        // Была открыта в другом слое (на странице, а теперь из окна над ней) — заново в нужном.
        if (this.shown && host !== this.host) this.close(true, false);
        this.host = host;
        this.docScope = host ? null : a.closest('[data-docs-scope]');
        // Документ карточки строки (окошко списка) — чья это карточка: сменилась — «Выберите документ» (`watchCard`).
        this.card = host ? null : (a.closest('turbo-frame#detail') ? this.cardKey() : null);
        const start = this.collect(a);
        this.reveal(instant);
        if (auto && !wide.matches) this.setHeight(Math.min(this.height, this.snaps()[1]));
        this.show(start);
    }

    // Вкладки — документы страницы (или окна, или места `data-docs-scope`), без повторов; фото из писем — одной вкладкой.
    // a — ссылка, по которой открыли (её место — номер вкладки), null — без открытого (смена карточки).
    collect(a = null) {
        const seen = new Set();
        this.items = [];
        for (const link of a ? [...this.links(), a] : this.links()) {
            const item = this.item(link);
            if (seen.has(item.key)) continue;
            seen.add(item.key);
            this.items.push(item);
        }
        // Фото из писем — одной вкладкой «Фото N» с сеткой, а не вкладкой на каждый кадр (в ящике ТС их бывает под сотню).
        let start = a ? this.items.findIndex((item) => item.key === this.key(a)) : -1;
        const shots = this.items.filter((item) => item.type === 'image' && /\/attachments\/\d+/.test(new URL(item.url).pathname));
        if (shots.length > 1) {
            const first = this.items.indexOf(shots[0]);
            const opened = start >= 0 ? shots.indexOf(this.items[start]) : -1;
            const pic = (item, p) => { const u = new URL(item.url); u.search = ''; u.searchParams.set(p, '1'); return u.href; };
            const group = {
                key: '#mail-photos', url: '#photos', type: 'photos', name: `Фото ${shots.length}`, file: '',
                photos: shots.map((item) => ({ t: pic(item, 'thumb'), s: pic(item, 'large') })), start: opened >= 0 ? opened : null,
            };
            this.items = this.items.filter((item) => !shots.includes(item));
            this.items.splice(first, 0, group);
            start = opened >= 0 ? first : (a ? this.items.findIndex((item) => item.key === this.key(a)) : -1);
        }
        // Вкладки — дверью сегмента (`.segment-fit` в `.segment-row`, 18.12.2026: свой вид вкладок снят).
        const seg = document.createElement('div');
        seg.className = 'segment segment-fit';
        this.tabsTarget.replaceChildren(seg);
        seg.replaceChildren(...this.items.map((item, i) => {
            const b = document.createElement('button');
            b.type = 'button';
            // Имя — своим блоком: в flex-кнопке «…» у голого текста не работает, и длинное резалось с обеих сторон.
            const label = document.createElement('span');
            label.className = 'truncate';
            label.textContent = item.name;
            b.append(label);
            b.title = item.name;
            b.dataset.action = 'docs#pick';
            b.dataset.index = i;
            return b;
        }));
        // Без открытого документа вкладка нужна и одна — по ней выбирают.
        this.tabsTarget.hidden = a ? this.items.length < 2 : this.items.length === 0;
        return start;
    }

    // Чья карточка в окошке списка — `data-peek` у `.detail-card` (x-ui.detail); заготовка или пустой фрейм — ''.
    cardKey() {
        return document.querySelector('turbo-frame#detail .detail-card')?.dataset.peek ?? '';
    }

    // Окошко списка сменило машину (↑/↓, другая строка, строка ушла из списка), а открыт документ прежней — вместо него
    // «Выберите документ» (09.11.2026, владелец: «переключаюсь на другую тачку, а документ забываю кликнуть, и мне кажется,
    // что это документ к этой тачке — уже много раз неприятные казусы были»). Шторка остаётся открытой, вкладки — документы
    // новой машины, как только её карточка пришла. Та же карточка заново (сохранили форму) — документ остаётся.
    watchCard() {
        const frame = document.querySelector('turbo-frame#detail');
        if (frame === this.cardFrame) return;
        this.cardWatch?.disconnect();
        this.cardFrame = frame;
        if (!frame) return;
        this.cardWatch = new MutationObserver(() => {
            if (!this.shown || this.host || this.card === null) return;
            const key = this.cardKey();
            if (key === this.card) return;
            this.card = key;
            this.blank();
        });
        this.cardWatch.observe(frame, { childList: true });
    }

    blank() {
        ++this.token;
        clearTimeout(this.countTimer);
        this.view?.destroy();
        this.view = null;
        this.index = -1;
        this.docScope = null;
        this.collect(null);
        this.title('Документ не выбран');
        this.countTarget.textContent = '';
        this.countTarget.classList.remove('is-shown');
        [this.rotateTarget, this.printTarget, this.scanTarget, this.shareTarget, this.downloadTarget, this.dealTarget].forEach((el) => { el.hidden = true; });
        const empty = document.createElement('div');
        empty.className = 'docs-empty';
        empty.textContent = this.items.length ? 'Документ не выбран' : 'Документов нет';
        this.bodyTarget.replaceChildren(empty);
    }

    pick(event) {
        const i = Number(event.currentTarget.dataset.index);
        if (i !== this.index) this.show(i);
    }

    async show(i) {
        const item = this.items[i];
        if (!item) return;
        this.index = i;
        const tabs = this.tabsTarget.querySelectorAll('.segment > button');
        tabs.forEach((b, n) => b.toggleAttribute('aria-current', n === i));
        tabs[i]?.scrollIntoView({ inline: 'center', block: 'nearest' });
        clearTimeout(this.countTimer);
        this.countTarget.textContent = '';
        this.countTarget.classList.remove('is-shown');
        this.scanTarget.hidden = !this.scanFile(item);
        this.dealTarget.hidden = !item.deal;
        closeDealMenu();
        this.downloadTarget.href = item.url;
        this.describe({ kind: item.type || null });
        // Небольшой файл (Excel, Word, текст) iPhone берёт сразу — «Поделиться» откроет лист в том же жесте.
        if (IOS && ['sheet', 'word', 'text'].includes(item.type)) warm(item.url, item.file || item.name).catch(() => {});
        const token = ++this.token;
        this.view?.destroy();
        this.view = null;
        const box = document.createElement('div');
        box.className = 'docs-view';
        this.bodyTarget.replaceChildren(box);
        const { render } = await (this.viewer ??= import('../docs/viewer.js'));
        if (token !== this.token) return;
        // Поворот помнится у документа: скан, пришедший боком, второй раз поворачивать не надо.
        const turn = `docs:rot:${item.key}`;
        const mine = (fn) => (...args) => { if (token === this.token) fn(...args); };
        const view = await render(box, item, {
            count: mine((text) => this.pageCount(text)),
            info: mine((info) => this.describe(info)),
            file: (file) => {
                known(item.url, file);
                item.ext ||= extOf(file.name);
            },
            retry: mine(() => this.show(i)),
            rotation: Number(store.get(turn)) || 0,
            rotated: (deg) => store.set(turn, String(deg)),
        });
        if (token !== this.token) { view?.destroy(); return; }
        this.view = view;
    }

    // Имя в полосе — с расширением; не влезло — «…» посередине: конец имени и расширение видны всегда. Режет скрипт, а не
    // text-overflow: тот оставляет после «…» пустоту до хвоста.
    title(name, ext = '') {
        const base = ext && name.toLowerCase().endsWith(`.${ext}`) ? name.slice(0, -ext.length - 1) : name;
        this.named = { base, ext: ext ? `.${ext}` : '' };
        this.nameTarget.title = base + this.named.ext;
        this.fitName();
    }

    fitName() {
        const el = this.nameTarget;
        if (!this.named || !el.clientWidth && el.textContent) return;
        const { base, ext } = this.named;
        const fits = (text) => { el.textContent = text; return el.scrollWidth <= el.clientWidth; };
        if (fits(base + ext)) return;
        const tail = base.slice(-3).trimStart() + ext;
        let lo = 1, hi = Math.max(1, base.length - 4);
        while (lo < hi) {
            const mid = (lo + hi + 1) >> 1;
            if (fits(`${base.slice(0, mid).trimEnd()}…${tail}`)) lo = mid; else hi = mid - 1;
        }
        el.textContent = `${base.slice(0, lo).trimEnd()}…${tail}`;
    }

    // Расширение открытого файла; у письма, сетки фото и своего HTML-документа файла нет. webp сервер отдаёт JPEG-ом.
    ext(item, kind) {
        if (['letter', 'photos', 'html'].includes(kind)) return '';
        const ext = kind === 'pdf' || kind === 'word' ? EXTS[kind] : item.ext || EXTS[kind] || '';
        return ext === 'webp' ? 'jpg' : ext;
    }

    // Имя и кнопки полосы по тому, что открылось: поворот — у фото и сканов (не у своих счетов и актов), печать — PDF и
    // свой документ на компьютере, «Поделиться» и «Скачать» — по устройству.
    describe({ kind, ours, broken, lost } = {}) {
        this.kind = kind;
        const item = this.items[this.index];
        if (!item) return;
        const ext = this.ext(item, kind);
        this.title(item.name, ext);
        const phone = coarse.matches;
        const page = kind === 'html';
        const file = !!kind && !page && !lost && !['letter', 'photos'].includes(kind);
        const share = phone && (page ? !broken : file && (canShareExt(ext) || (kind === 'image' && !ext && canShareExt('jpg'))));
        this.rotateTarget.hidden = broken || !(kind === 'image' || (kind === 'pdf' && !ours));
        this.shareTarget.hidden = !share;
        this.downloadTarget.hidden = !file || (IOS && share);
        this.printTarget.hidden = phone || broken || !['pdf', 'html'].includes(kind);
        if (lost) this.scanTarget.hidden = true;
    }

    // Номер страницы капсулой внизу: виден, пока листают, гаснет через полторы секунды.
    pageCount(text) {
        const c = this.countTarget;
        c.textContent = text;
        c.classList.add('is-shown');
        clearTimeout(this.countTimer);
        this.countTimer = setTimeout(() => c.classList.remove('is-shown'), 1500);
    }

    rotate() {
        this.view?.rotate?.();
    }

    // «Поделиться» на телефоне — лист с самим файлом; свой HTML-документ файла не имеет — печать, в ней «Поделиться» системы.
    share() {
        const item = this.items[this.index];
        if (!item) return;
        if (this.kind === 'html') { this.view?.print?.(); return; }
        shareFile(item.url, item.file || item.name);
    }

    // «Скачать»: ссылка скачивает сама, на iPhone без листа файлов — дверью `saveFile`.
    save(event) {
        if (!IOS) return;
        event.preventDefault();
        const item = this.items[this.index];
        if (item) saveFile(item.url, item.file || item.name);
    }

    warm() {
        const item = this.items[this.index];
        if (item && this.kind !== 'html') warm(item.url, item.file || item.name).catch(() => {});
    }

    print() {
        this.view?.print?.();
    }

    // Куда отдать открытый файл как документ: фото вложения письма (не из архива) — машине страницы или читалке «Завести».
    scanFile(item) {
        if (item.type !== 'image') return null;
        const url = new URL(item.url, location.href);
        const id = !url.searchParams.has('entry') && url.pathname.match(ATTACHMENT)?.[1];
        if (!id) return null;
        const outside = (el) => !el.closest('dialog');
        const reader = [...document.querySelectorAll('[data-scan-reader]')].find(outside);
        const car = [...document.querySelectorAll('[data-car-doc]')].find(outside);
        return reader || car ? { reader, car, id } : null;
    }

    // «Это… ⌄»: меню видов под кнопкой; выбрали — файл в сделку, пузырь чата перерисовывается (`chat:filed` у ссылки), покупателя
    // ещё нет (черновик) — шторка закрывается и открывается сделка.
    deal() {
        const item = this.items[this.index];
        if (!item?.deal) return;
        dealMenu({ anchor: this.dealTarget, host: this.element, current: item.link?.dataset.dealAs, onPick: async (as) => {
            const done = await fileToDeal(item.url, as);
            if (!done) return;
            if (item.link) { item.link.dataset.dealAs = as; item.link.dispatchEvent(new CustomEvent('chat:filed', { bubbles: true })); }
            if (done.open) { this.close(); openDeal(done.open); }
        } });
    }

    async scan() {
        const target = this.scanFile(this.items[this.index] ?? {});
        if (!target) return;
        if (target.reader) {
            target.reader.dispatchEvent(new CustomEvent('reader:add', { detail: { id: target.id } }));
            return window.toast?.('Файл в чтении');
        }
        const r = await post(target.car.dataset.carDoc, { file: target.id });
        const data = await r?.json().catch(() => null);
        if (data?.toast) window.toast?.(data.toast);
    }

    reveal(instant) {
        if (this.shown) return;
        const el = this.element;
        el.classList.remove('is-closing');
        el.classList.toggle('is-instant', instant || reduce.matches);
        el.classList.toggle('docs-modal', !!this.host);
        if (this.host) {
            // Верхний слой над окном: живая, окно под ней не ловит ни касаний, ни Esc. Закрыли окно — и её.
            el.showModal();
            if (matchMedia('(hover: none)').matches && document.activeElement?.matches('button, a')) document.activeElement.blur();
            this.host.addEventListener('close', this.onHostClose, { once: true });
        } else {
            // Не модальная: open без showModal — фокус остаётся в поле, страница живая.
            el.setAttribute('open', '');
            html.classList.add('docs-open');
        }
        this.relayout();
        this.remember();
    }

    relayout() {
        if (!this.shown) return;
        if (wide.matches) this.setWidth(this.wanted());
        else this.setHeight(this.startHeight());
    }

    // instant — без анимации (уход со страницы, смена слоя); unwind — снять свою запись в истории, если она сверху.
    close(instant = false, unwind = true) {
        closeDealMenu();
        if (!this.shown || this.element.classList.contains('is-closing')) return;
        this.token++;
        if (unwind) overlays.shut('docs');
        // Ждём конца анимации или 400 мс — что раньше; второе снимается. Иначе оставшийся слушатель animationend
        // ловил конец анимации следующего открытия и тут же закрывал шторку: второй документ из «···» не открывался.
        let timer;
        const done = () => {
            this.element.removeEventListener('animationend', done);
            clearTimeout(timer);
            if (!this.shown) return;
            this.element.classList.remove('is-closing');
            this.element.close();
            this.closed();
        };
        if (instant === true || reduce.matches) { done(); return; }
        this.element.classList.add('is-closing');
        this.element.addEventListener('animationend', done);
        timer = setTimeout(done, 400);
    }

    // Диалог закрылся (своей кнопкой или чужим closeSheet — переход по ссылке из модальной шторки): убрать вид.
    // Событие close приходит задачей позже — к тому времени шторку могли открыть снова.
    closed() {
        if (this.shown) return;
        this.token++;
        this.element.classList.remove('is-closing', 'docs-modal');
        html.classList.remove('docs-open');
        this.host?.removeEventListener('close', this.onHostClose);
        this.host = null;
        this.docScope = null;
        if (overlays.isOpen('docs')) overlays.shut('docs');
        clearTimeout(this.countTimer);
        this.view?.destroy();
        this.view = null;
        this.bodyTarget.replaceChildren();
    }

    // Esc — не поверх фото во весь экран и не поверх шторки-диалога; модальную закрывает cancel.
    escape(event) {
        if (!this.shown || this.host || document.querySelector('dialog:modal')) return;
        event.preventDefault();
        this.close();
    }

    cancel(event) {
        event.preventDefault();
        this.close();
    }

    // Модальная: нажатие мимо листа (по окну под ней) закрывает её.
    backdrop(event) {
        if (!this.host || event.target !== this.element) return;
        const r = this.element.getBoundingClientRect();
        if (event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom) this.close();
    }

    // ——— «Назад» на телефоне: своя запись в истории поверх страницы (или окна, над которым шторка) — overlays.js

    remember() {
        if (!wide.matches) overlays.open('docs', { close: () => this.close(false, false) });
    }

    // ——— высота на телефоне

    get vh() { return keyboard().height; }

    // Выше шапки лист не уходит: её кнопки нужны и при открытом документе.
    maxHeight() {
        const header = document.querySelector('.header')?.getBoundingClientRect().bottom ?? 0;
        return Math.round(this.vh - Math.max(header, 0) - 8);
    }

    snaps() {
        const max = this.maxHeight();
        return SNAPS.map((f) => Math.min(Math.round(this.vh * f), max));
    }

    startHeight() {
        const saved = Number(store.get('docs:h'));
        const snaps = this.snaps();
        const h = saved > 0 && saved < 1 ? saved * this.vh : this.vh * SNAPS[1];
        return Math.min(Math.max(h, snaps[0]), snaps[2]);
    }

    setHeight(h) {
        this.height = Math.max(0, Math.round(h));
        html.style.setProperty('--docs-h', `${this.height}px`);
    }

    // Встал — промис: поле поднимают над листом, когда он уже на месте.
    settle(h) {
        const el = this.element;
        if (reduce.matches || Math.round(h) === this.height) { this.setHeight(h); return Promise.resolve(); }
        el.classList.add('is-settling');
        document.documentElement.classList.add('docs-settling');
        this.setHeight(h);
        clearTimeout(this.settling);
        return new Promise((done) => {
            this.settling = setTimeout(() => { el.classList.remove('is-settling'); document.documentElement.classList.remove('docs-settling'); done(); }, 350);
        });
    }

    // Экран повернули, клавиатура поменяла высоту — лист не выше доступного.
    fit() {
        if (!this.shown) return;
        if (wide.matches) { this.setWidth(this.wanted()); return; }
        const max = this.maxHeight();
        if (this.height > max) this.setHeight(max);
    }

    dragStart(e) {
        if (wide.matches || this.drag || (e.pointerType === 'mouse' && (e.button !== 0 || e.target.closest('button, a')))) return;
        this.drag = { y: e.clientY, h: this.height, moved: false, id: e.pointerId, fling: fling() };
        this.drag.fling.add(e.timeStamp, e.clientY);
        addEventListener('pointermove', this.onMove);
        addEventListener('pointerup', this.onUp);
        addEventListener('pointercancel', this.onUp);
    }

    dragMove(e) {
        const d = this.drag;
        if (!d || e.pointerId !== d.id) return;
        const dy = e.clientY - d.y;
        if (!d.moved) {
            if (Math.abs(dy) < 8) return;
            d.moved = true;
            this.element.classList.add('is-dragging');
        }
        d.fling.add(e.timeStamp, e.clientY);
        const max = this.maxHeight();
        const h = d.h - dy;
        this.setHeight(h > max ? max + Math.pow(h - max, .6) : h);
    }

    dragEnd(e) {
        const d = this.drag;
        if (!d || e.pointerId !== d.id) return;
        this.drag = null;
        removeEventListener('pointermove', this.onMove);
        removeEventListener('pointerup', this.onUp);
        removeEventListener('pointercancel', this.onUp);
        if (!d.moved) return;
        this.element.classList.remove('is-dragging');
        // Отпустили после перетаскивания — нажатие по вкладке под пальцем не считается.
        const swallow = (ev) => { ev.stopPropagation(); ev.preventDefault(); };
        this.element.addEventListener('click', swallow, { capture: true, once: true });
        setTimeout(() => this.element.removeEventListener('click', swallow, { capture: true }), 50);
        const v = d.fling.speed();
        const snaps = this.snaps();
        // Взмах добавляет не больше 150 px; с клавиатурой лист низкий и порог закрытия крошечный — жест вниз только
        // убирает клавиатуру, лист остаётся (07.10.2026, окна «норовят закрыться»).
        const aim = this.height - Math.max(-150, Math.min(150, v * 180));
        if (this.kb) { document.activeElement?.blur(); this.settle(Math.max(this.height, snaps[0])); return; }
        if (aim < snaps[0] * .7) { this.close(); return; }
        const h = snaps.reduce((a, b) => (Math.abs(b - aim) < Math.abs(a - aim) ? b : a));
        this.settle(h);
        if (!this.kb) store.set('docs:h', (h / this.vh).toFixed(3));
    }

    // Клавиатура (keyboard.js): лист ужимается, чтобы над ним было видно поле; ушла — прежняя высота. Поле поднимается
    // над листом один раз — когда лист встал (раньше — двумя таймерами 360 и 380 мс поверх сдвига iOS).
    keyboard({ open, height }) {
        // Высота листа — по видимой части; событие идёт и на каждый сдвиг экрана с клавиатурой, а высота от него не меняется.
        if (height !== this.fitFor) { this.fitFor = height; this.fit(); }
        if (open === this.kb) return;
        this.kb = open;
        if (!this.shown || this.host || wide.matches) return;
        let done = Promise.resolve();
        if (open) {
            this.beforeKb = this.height;
            const cap = Math.round(this.vh * .42);
            if (this.height > cap) done = this.settle(cap);
        } else if (this.beforeKb) {
            this.settle(Math.min(this.beforeKb, this.maxHeight()));
            this.beforeKb = 0;
        }
        const field = document.activeElement;
        if (open && field?.matches('input, textarea, select')) done.then(() => this.keepVisible(field));
    }

    focused(e) {
        const field = e.target;
        if (!this.shown || this.host || wide.matches || !field.matches?.('input, textarea, select') || this.element.contains(field)) return;
        // Клавиатуры ещё нет — поле поднимет keyboard(), когда она встанет. Лист во весь экран, а человек взялся за поле
        // — опускаем до середины, иначе поле некуда поднять.
        if (!this.kb) {
            const mid = this.snaps()[1];
            if (this.height > mid) this.settle(mid);
            return;
        }
        // Переход «Далее» между полями с открытой клавиатурой.
        requestAnimationFrame(() => this.keepVisible(field));
    }

    // Поле с фокусом — над листом и видимой плашкой действий (под клавиатурой её нет), под шапкой.
    keepVisible(field) {
        if (!this.shown || !field.isConnected || document.activeElement !== field) return;
        const r = field.getBoundingClientRect();
        const { top, bottom } = pageEdges(this.element.getBoundingClientRect().top);
        if (r.bottom > bottom - 12) scrollByY(r.bottom - bottom + 24);
        else if (r.top < top + 8) scrollByY(r.top - top - 24);
    }

    // ——— ширина на компьютере

    // Ширина, которую выбрал человек (или 44 % экрана); сама панель — в пределах 24rem…60 % экрана сейчас.
    wanted() {
        return Number(store.get('docs:w')) || innerWidth * .44;
    }

    setWidth(w) {
        const max = Math.round(innerWidth * .6);
        this.width = Math.round(Math.min(max, Math.max(384, w || 0)));
        html.style.setProperty('--docs-w', `${this.width}px`);
    }

    resizeStart(e) {
        if (!wide.matches || e.button !== 0) return;
        e.preventDefault();
        const move = (ev) => this.setWidth(innerWidth - ev.clientX);
        const up = () => {
            removeEventListener('pointermove', move);
            removeEventListener('pointerup', up);
            this.element.classList.remove('is-resizing');
            document.documentElement.classList.remove('docs-resizing');
            store.set('docs:w', String(this.width));
        };
        this.element.classList.add('is-resizing');
        document.documentElement.classList.add('docs-resizing');
        addEventListener('pointermove', move);
        addEventListener('pointerup', up);
    }
}
