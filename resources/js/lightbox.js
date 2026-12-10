// Просмотр фото во весь экран — один на сайт, CRM и парковку (PhotoSwipe 5, грузится при первом открытии).
// Кадр едет за пальцем, листается и из зума, щипок и двойной тап — зум, смахивание вниз — закрыть; тап
// прячет кнопки, а не закрывает. Открытый просмотр — запись в истории: «Назад» и свайп от края закрывают
// его, а не страницу и не шторку под ним. Живёт в своём модальном <dialog>: так он встаёт поверх окна писем
// (top layer), а окно под ним не ловит ни касаний, ни Esc; шторка подтверждения открывается поверх него.
//
// Размеров кадров в базе нет: пропорцию даёт миниатюра, длинная сторона — 1600 (столько после
// PhotoIngest). Кадр, чья пропорция не сошлась с полным файлом, перерисовывается по нему.
// На телефоне кадр — сжатая версия (mid, w960): оригинал вдвое-втрое тяжелее и на экране не отличим;
// он подгружается, только когда кадр увеличили, и отдаётся «Скачать».
import * as overlays from './overlays';
import { reloadForBuild } from './reload-guard';

const LONG = 1600;
const phone = () => matchMedia('(max-width: 1023.98px)').matches;
const sizes = new Map(); // адрес миниатюры → { w, h }
let loaded = null;
// Не пришёл кусок (окно со старой сборкой после выкладки) — не запоминать отказ навсегда, а взять новую сборку.
const load = () => (loaded ??= Promise.all([import('photoswipe'), import('photoswipe/style.css')]).then(([m]) => m.default)
    .catch((error) => { loaded = null; reloadForBuild(); throw error; }));

const path = (d) => `<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${d}"/></svg>`;
export const ICONS = {
    close: 'M6 6l12 12M18 6 6 18',
    prev: 'm15 6-6 6 6 6',
    next: 'm9 6 6 6-6 6',
    zoom: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14Zm9 2-4-4M8 11h6M11 8v6',
    download: 'M12 4v11m0 0-4-4m4 4 4-4M5 20h14',
    eye: 'M2.5 12s3.5-6.5 9.5-6.5S21.5 12 21.5 12s-3.5 6.5-9.5 6.5S2.5 12 2.5 12Zm9.5 3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z',
    'eye-off': 'M3 3l18 18M10.6 5.8A10.5 10.5 0 0 1 12 5.5c6 0 9.5 6.5 9.5 6.5a17 17 0 0 1-2.6 3.4M6.6 6.6C4 8.5 2.5 12 2.5 12s3.5 6.5 9.5 6.5c1.6 0 3-.4 4.2-1M9.9 9.9a3 3 0 0 0 4.2 4.2',
    rotate: 'M20 4v6h-6M19.4 10A8 8 0 1 0 20 14',
    // Звезда главного фото (как метка на плитке, `components/ui/star.blade.php`).
    star: 'M12 3.2l2.7 5.5 6 .9-4.35 4.25 1.03 6-5.38-2.83-5.38 2.83 1.03-6L3.3 9.6l6-.9z',
    // Лист с загнутым углом: «Это документ» — кадр в документы машины (`CarFieldController::document`).
    paper: 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Zm0 0v5h5M9 13h6M9 17h6',
    trash: 'M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6',
};

// Пропорция кадра: у загруженной миниатюры — сразу, иначе загрузить её (w320 — десятки килобайт).
function probe(url, el) {
    if (sizes.has(url)) return Promise.resolve(sizes.get(url));
    const done = (w, h) => { const s = scale(w, h); sizes.set(url, s); return s; };
    if (el?.complete && el.naturalWidth) return Promise.resolve(done(el.naturalWidth, el.naturalHeight));
    return new Promise((resolve) => {
        const img = new Image();
        img.onload = () => resolve(done(img.naturalWidth, img.naturalHeight));
        img.onerror = () => resolve(null);
        img.src = url;
    });
}

function scale(w, h) {
    const k = LONG / Math.max(w, h, 1);
    return { w: Math.round(w * k), h: Math.round(h * k) };
}

const withTimeout = (p, ms) => Promise.race([p, new Promise((r) => setTimeout(() => r(null), ms))]);

// ---- история: своя запись поверх страницы, шторки или карточки строки (overlays.js) — «Назад» закрывает просмотр.

let current = null; // открытый просмотр
let byBack = false; // закрыт «Назад»: запись уже снята
document.addEventListener('turbo:before-cache', () => current?.destroy());

const remember = () => overlays.open('lightbox', { close: () => { byBack = true; current?.close(); } });
function unwind() {
    if (byBack) { byBack = false; return; }
    overlays.shut('lightbox');
}

/**
 * items: [{ src, mid?, thumb?, el?, download? }] — полный кадр, сжатая версия для телефона, миниатюра (для
 *   пропорции), элемент-миниатюра на странице (кадр вырастает из него и уходит в него), адрес «Скачать»
 *   (по умолчанию src).
 * actions: [{ name, icon, title, run(index, button), iconFor?(index), titleFor?(index), shown?(index), activeFor?(index), html?, order? }] — свои кнопки
 * (activeFor — состояние «включено»: класс `is-on`, звезда главного залита лаймом).
 * download: кнопка «Скачать». onChange(index) — кадр сменился. onClose(index) — просмотр закрыт.
 * Возвращает { items, index, refresh(items, index), reload(items), redraw(), spin(id, turns), close(), destroy() }.
 */
export async function openLightbox({ items, index = 0, actions = [], download = false, onChange, onClose }) {
    const PhotoSwipe = await load();
    if (!items.length) return null;
    index = Math.min(Math.max(0, index), items.length - 1);

    const view = { index, items, pswp: null, closed: false, host: null };
    const data = (list) => list.map((it) => {
        const s = sizes.get(it.thumb || it.src);
        return { src: (phone() && it.mid) || it.src, full: it.src, width: s?.w || LONG, height: s?.h || Math.round(LONG * .75), msrc: it.el?.currentSrc || it.thumb, element: it.el, sized: !!s, item: it };
    });
    const measure = (i) => {
        const it = view.items[i];
        if (!it || sizes.has(it.thumb || it.src)) return Promise.resolve();
        return probe(it.thumb || it.src, it.el).then((s) => {
            const pswp = view.pswp;
            if (!s || !pswp || pswp.isDestroying) return;
            const d = pswp.options.dataSource[i];
            if (d && !d.sized) { Object.assign(d, { width: s.w, height: s.h, sized: true }); pswp.refreshSlideContent(i); }
        });
    };
    // Плашки кнопок — сверху («Скачать», корзина, знак, закрыть) и снизу (глаз, поворот, зум) — прямо в окне просмотра,
    // поверх PhotoSwipe, а не внутри его полос (владелец 05.10.2026: обе должны размывать кадр). У корня и полос
    // PhotoSwipe will-change: opacity — для backdrop-filter это граница фона: внутри неё размывать нечего, плашка выходит
    // просто полупрозрачной. Снаружи она размывает уже нарисованный кадр. Видимость и «можно увеличить» зеркалим
    // классами окна. Узлы переезжают вместе с обработчиками; пересборка (reload) снимает прежние плашки.
    const pills = (pswp) => {
        view.host.querySelectorAll('.lb-pill').forEach((n) => n.isConnected && !pswp.element.contains(n) && n.remove());
        const top = document.createElement('div');
        top.className = 'lb-pill lb-pill--top';
        top.append(...[...(pswp.topBar?.children ?? [])].filter((n) => n.classList.contains('pswp__button')));
        const bottom = pswp.element.querySelector('.lb-pill--bottom');
        // Счётчик «6 / 10» — своей плашкой слева сверху (PhotoSwipe обновляет его по ссылке на узел).
        const left = document.createElement('div');
        left.className = 'lb-pill lb-pill--left';
        left.append(...[...(pswp.topBar?.children ?? [])].filter((n) => n.classList.contains('pswp__counter')));
        view.host.append(left, top, ...(bottom ? [bottom] : []));
        const mirror = () => {
            const c = pswp.element.classList;
            view.host.classList.toggle('lb-ui', c.contains('pswp--ui-visible') && !pswp.isDestroying && !view.closed);
            view.host.classList.toggle('lb-zoomable', c.contains('pswp--zoom-allowed'));
            view.host.classList.toggle('lb-one', c.contains('pswp--one-slide'));
        };
        const watch = new MutationObserver(mirror);
        watch.observe(pswp.element, { attributes: true, attributeFilter: ['class'] });
        pswp.on('close', () => view.host.classList.remove('lb-ui'));
        pswp.on('destroy', () => watch.disconnect());
        mirror();
    };
    // Лента миниатюр внизу (владелец 12.10.2026: «удобно переключаться»): кадры узкие, текущий шире (как в «Фото»
    // iPhone, 03.12.2026) и по центру, нажатие — этот кадр. Своим узлом в окне просмотра, как плашки: видна и прячется вместе с ними.
    // Пересборка (refresh, reload) ставит новую. group у кадра (стадия ТС) — отступ между кусками, без подписей.
    // Миниатюра — thumb кадра (w320, ?thumb=1): зовущие дают маленькую версию, полный кадр сюда не годится.
    // Сама лента нажатий не ловит (pointer-events только у кадров): пустые края и щели — по-прежнему кадр под ней.
    const strip = (pswp, list) => {
        view.host.querySelector('.lb-strip')?.remove();
        if (list.length < 2) return;
        const el = document.createElement('div');
        el.className = 'lb-strip';
        const thumbs = list.map((it, i) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.tabIndex = -1;
            b.className = 'lb-thumb' + (i && (it.group ?? '') !== (list[i - 1].group ?? '') ? ' lb-thumb--gap' : '');
            b.setAttribute('aria-label', `Фото ${i + 1}`);
            const img = Object.assign(document.createElement('img'), { alt: '', loading: 'lazy', decoding: 'async', draggable: false });
            img.src = it.thumb || it.src;
            b.append(img);
            b.addEventListener('click', (e) => { e.stopPropagation(); if (pswp.currIndex !== i) pswp.goTo(i); });
            return b;
        });
        el.append(...thumbs);
        // Листают ленту пальцем — не выдёргивать её к текущему кадру из-под пальца.
        let touched = 0;
        el.addEventListener('pointerdown', () => { touched = Date.now(); }, { passive: true });
        // Колесо мыши вертикальное, лента горизонтальная: без этого обычной мышью её не прокрутить.
        el.addEventListener('wheel', (e) => {
            touched = Date.now();
            if (Math.abs(e.deltaX) >= Math.abs(e.deltaY)) return;
            el.scrollLeft += e.deltaY * (e.deltaMode === 1 ? 16 : e.deltaMode === 2 ? el.clientWidth : 1);
        }, { passive: true });
        view.host.append(el);
        const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
        const hidden = (i) => list[i].el?.closest('.photo-cell')?.dataset.hidden === '1';
        const mark = (i, on) => {
            const b = thumbs[i];
            if (!b) return;
            b.classList.toggle('is-current', on);
            b.tabIndex = on ? 0 : -1; // Tab попадает в ленту одной кнопкой (текущей), дальше ←/→ просмотра
            if (on) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
            b.classList.toggle('is-hidden', hidden(i));
        };
        let last = -1;
        const sync = () => {
            const at = pswp.currIndex;
            // Тот же кадр — это redraw (глаз, «Скрыть все»): перечитать скрытые у всех; иначе меняются две миниатюры.
            if (at === last) thumbs.forEach((b, i) => b.classList.toggle('is-hidden', hidden(i)));
            else { mark(last, false); mark(at, true); }
            const b = thumbs[at];
            if (b && at !== last && (last < 0 || Date.now() - touched > 1500)) {
                // Сама лента, без scrollIntoView: тот тянул бы и прокрутку страницы под окном. 'auto' — не 'instant':
                // его старый WebKit не знает и бросает TypeError.
                const left = b.offsetLeft - (el.clientWidth - b.offsetWidth) / 2;
                el.scrollTo({ left, behavior: last < 0 || calm ? 'auto' : 'smooth' });
            }
            last = at;
        };
        pswp.on('change', sync);
        sync();
    };
    // Место под лентой на ПК — из тех же переменных, что её вёрстка (px, без calc: их читает paddingFn).
    const STRIP_DESKTOP = matchMedia('(min-width: 1024px)');
    const stripRoom = () => {
        const css = getComputedStyle(view.host);
        const px = (name) => parseFloat(css.getPropertyValue(name)) || 0;
        return px('--lb-strip-inset') + px('--lb-thumb-h') + 2 * px('--lb-strip-pad') + px('--lb-strip-gap');
    };
    const around = (i) => { for (let k = -1; k <= 2; k++) measure(((i + k) % view.items.length + view.items.length) % view.items.length); };

    const build = (list, at, animate) => {
        const pswp = new PhotoSwipe({
            dataSource: data(list),
            index: at,
            appendToEl: view.host,
            bgOpacity: 1,
            showHideAnimationType: animate && list[at]?.el ? 'zoom' : (animate ? 'fade' : 'none'),
            imageClickAction: 'zoom',
            clickToCloseNonZoomable: false,
            tapAction: 'toggle-controls',
            bgClickAction: 'close',
            wheelToZoom: true,
            loop: list.length > 2,
            // На ПК кадр вписывается над лентой; на телефоне она стеклом поверх, как в «Фото» iOS.
            paddingFn: () => ({ top: 0, left: 0, right: 0, bottom: list.length > 1 && STRIP_DESKTOP.matches ? stripRoom() : 0 }),
            returnFocus: false,
            trapFocus: false, // шторка подтверждения поверх просмотра получает фокус
            errorMsg: 'Фото не загрузилось',
            closeTitle: 'Закрыть', zoomTitle: 'Увеличить', arrowPrevTitle: 'Предыдущее', arrowNextTitle: 'Следующее',
            closeSVG: path(ICONS.close), zoomSVG: path(ICONS.zoom), arrowPrevSVG: path(ICONS.prev), arrowNextSVG: path(ICONS.next),
        });
        // Миниатюра на странице обрезана object-fit: cover — кадр вырастает из видимой части.
        pswp.addFilter('thumbEl', (el, d) => (d.element?.getClientRects().length ? d.element : null));
        pswp.addFilter('placeholderSrc', (src, content) => content.data.msrc || src);
        pswp.addFilter('itemData', (d) => {
            if (d.element) d.thumbCropped = getComputedStyle(d.element).objectFit === 'cover';
            return d;
        });
        pswp.on('uiRegister', () => {
            if (download) {
                pswp.ui.registerElement({
                    name: 'download', order: 9, isButton: true, tagName: 'a', title: 'Скачать', html: path(ICONS.download),
                    onInit: (el, p) => {
                        // Как «Скачать» везде (file_controller): на телефоне — лист «Поделиться» с файлом, на компьютере — download.
                        el.setAttribute('download', '');
                        el.dataset.controller = 'file';
                        el.dataset.action = 'file#share';
                        el.dataset.fileName = 'Фото';
                        // Кадр медиатеки приходит адресом сайта, а смотрят его и с парковки и CRM: у чужого адреса
                        // download не работает (браузер уходит на картинку), а fetch для «Поделиться» упирается в CORS.
                        // /media и /hot отдаёт любой хост — берём тот же путь у своего.
                        const own = (href) => {
                            const u = new URL(href, location.href);
                            return u.origin !== location.origin && /^\/(media|hot)\//.test(u.pathname) ? u.pathname + u.search : u.href;
                        };
                        // Кадр медиатеки — webp: скачивают JPEG того же кадра (`/jpg/media/…`, 15.11.2026, владелец: «всех бесит webp»).
                        const jpeg = (href) => {
                            const u = new URL(href, location.href);
                            // Чистый кадр сотрудника (`/clean/{id}`, без знака) — тем же адресом с `/jpg`.
                            if (/^\/clean\/\d+(\/\d+)?$/.test(u.pathname)) return u.pathname.replace(/^(\/clean\/\d+).*$/, '$1/jpg');
                            return /^\/(media|hot)\/.+\.webp$/i.test(u.pathname) ? `/jpg${u.pathname}` : own(href);
                        };
                        const sync = () => { const d = p.currSlide?.data; if (d) el.href = jpeg(d.item.download || d.full); };
                        p.on('change', sync);
                        sync();
                    },
                });
            }
            // Скрыть, повернуть и увеличить — внизу по центру, под большим пальцем (владелец, 04.10.2026); остальное — сверху.
            const tools = actions.filter((a) => a.bottom);
            pswp.ui.registerElement({
                name: 'tools', appendTo: 'root', className: 'lb-pill lb-pill--bottom',
                onInit: (el, p) => {
                    const syncs = [];
                    const add = (name, title, icon, run, sync) => {
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.className = `pswp__button pswp__button--${name}`;
                        b.title = title;
                        b.setAttribute('aria-label', title);
                        b.innerHTML = path(icon);
                        b.addEventListener('click', (e) => { e.stopPropagation(); run(); });
                        el.append(b);
                        if (sync) syncs.push(() => sync(b));
                    };
                    tools.forEach((a) => add(a.name, a.title, ICONS[a.icon] || a.icon, () => a.run(p.currIndex), (b) => {
                        if (a.iconFor) b.innerHTML = path(ICONS[a.iconFor(p.currIndex)]);
                        if (a.titleFor) { b.title = a.titleFor(p.currIndex); b.setAttribute('aria-label', b.title); }
                        if (a.shown) b.hidden = !a.shown(p.currIndex);
                        if (a.activeFor) b.classList.toggle('is-on', a.activeFor(p.currIndex));
                    }));
                    add('zoom-tool', 'Увеличить', ICONS.zoom, () => p.toggleZoom());
                    const sync = () => syncs.forEach((f) => f());
                    p.on('change', sync);
                    sync();
                },
            });
            // html — своя разметка кнопки (значок со словом, «Это…» в чате, 10.12.2026), order — место в ряду (меньше — левее);
            // run получает и саму кнопку — к ней прикрепляют меню.
            actions.filter((a) => !a.bottom).forEach((a, k) => pswp.ui.registerElement({
                name: a.name, order: a.order ?? 12 + k, isButton: true, title: a.title, html: a.html ?? path(ICONS[a.icon] || a.icon),
                onInit: (el, p) => {
                    const sync = () => {
                        if (a.iconFor) el.innerHTML = path(ICONS[a.iconFor(p.currIndex)]);
                        if (a.titleFor) { el.title = a.titleFor(p.currIndex); el.setAttribute('aria-label', el.title); }
                        if (a.shown) el.hidden = !a.shown(p.currIndex);
                    };
                    p.on('change', sync);
                    sync();
                },
                onClick: (e, el, p) => a.run(p.currIndex, el),
            }));
        });
        // Пропорция по миниатюре не сошлась с полным кадром (другая обрезка, чужой файл) — перерисовать по кадру.
        pswp.on('loadComplete', ({ content }) => {
            const img = content.element;
            const d = pswp.options.dataSource[content.index];
            if (!img?.naturalWidth || !d || pswp.isDestroying) return;
            if (Math.abs(img.naturalWidth / img.naturalHeight - d.width / d.height) < .02) return;
            const s = scale(img.naturalWidth, img.naturalHeight);
            sizes.set(d.item.thumb || d.src, s);
            Object.assign(d, { width: s.w, height: s.h, sized: true });
            pswp.refreshSlideContent(content.index);
        });
        // Увеличили кадр сверх «по экрану» — подменить сжатую версию оригиналом (размеры те же, кадр не дёрнется).
        const sharpen = () => {
            const slide = pswp.currSlide, d = slide?.data, img = slide?.content?.element;
            if (!d || d.src === d.full || d.sharp || !img || slide.currZoomLevel <= slide.zoomLevels.fit * 1.05) return;
            d.sharp = true;
            const full = new Image();
            full.onload = () => { if (img.isConnected) img.src = d.full; };
            full.src = d.full;
        };
        pswp.on('zoomPanUpdate', sharpen);
        // Шторка подтверждения поверх просмотра (фокус ушёл в неё): Esc и стрелки — её.
        pswp.on('keydown', (e) => {
            const a = document.activeElement;
            if (a && a !== document.body && !view.host.contains(a)) e.preventDefault();
        });
        pswp.on('change', () => {
            view.index = pswp.currIndex;
            around(pswp.currIndex);
            onChange?.(pswp.currIndex);
        });
        pswp.on('destroy', () => { if (view.closed) { view.host?.close(); view.host?.remove(); } });
        pswp.on('close', () => {
            if (view.pswp !== pswp) return;
            view.closed = true;
            current = null;
            document.body.classList.remove('viewer-open');
            unwind();
            onClose?.(view.index);
        });
        // Скрытый кадр — чёрно-белым и во весь экран, как на плитке (23.11.2026, владелец). Слайд вставляется — по его кадру;
        // глаз нажали (redraw шлёт change) — по всем слайдам, что сейчас в ленте просмотра.
        const hiddenAt = (i) => pswp.options.dataSource[i]?.item?.el?.closest('.photo-cell')?.dataset.hidden === '1';
        pswp.on('contentAppend', ({ content }) => content.element?.classList?.toggle('lb-hidden', hiddenAt(content.index)));
        // Поверх скрытого — большой полупрозрачный перечёркнутый глаз по центру (тот же день, владелец: «чтобы было понятно»);
        // нажатий не ловит, зум и листание идут сквозь него.
        const eyeMark = Object.assign(document.createElement('div'), { className: 'lb-hidden-mark', innerHTML: path(ICONS['eye-off']) });
        view.host.append(eyeMark);
        pswp.on('change', () => {
            pswp.mainScroll.itemHolders.forEach((h) => {
                const s = h.slide;
                s?.content?.element?.classList?.toggle('lb-hidden', hiddenAt(s.index));
            });
            eyeMark.classList.toggle('is-on', hiddenAt(pswp.currIndex));
        });
        pswp.init();
        pills(pswp);
        strip(pswp, list);
        view.pswp = pswp;
        return pswp;
    };

    // Первый кадр ждём до секунды — иначе он вырастет из пропорции 4:3 и дёрнется.
    const first = items[index];
    await withTimeout(probe(first.thumb || first.src, first.el), 1000);
    current?.destroy();
    const api = {
        get index() { return view.index; },
        get items() { return view.items; },
        close() { view.pswp?.close(); },
        destroy() {
            const p = view.pswp;
            view.pswp = null;
            view.closed = true;
            current = null;
            document.body.classList.remove('viewer-open');
            p?.destroy();
            view.host?.close();
            view.host?.remove();
        },
        // Кнопки полосы заново по текущему кадру (глаз сменил иконку, пока сервер ещё отвечает).
        redraw() { view.pswp?.dispatch('change'); },
        // Поворот на экране, пока сервер крутит файл: картинка текущего слайда CSS-ом, боком — вписать в экран.
        spin(id, turns) {
            const p = view.pswp, slide = p?.currSlide, img = slide?.content?.element;
            if (!img || String(slide.data.item?.id) !== String(id)) return;
            const zoom = slide.currZoomLevel || 1, w = slide.data.width * zoom, h = slide.data.height * zoom;
            const k = turns % 2 ? Math.min(p.viewportSize.x / h, p.viewportSize.y / w) : 1;
            if (!matchMedia('(prefers-reduced-motion: reduce)').matches) img.style.transition = 'rotate .16s, scale .16s';
            img.style.rotate = `${turns * 90}deg`;
            img.style.scale = String(k);
        },
        // Файлы повернулись: собрать просмотр заново на том же кадре, когда новый кадр уже в кэше — без мигания.
        async reload(list) {
            const it = list.find((x) => String(x.id) === String(view.items[view.index]?.id));
            const src = it && ((phone() && it.mid) || it.src);
            if (src) {
                await withTimeout(new Promise((resolve) => {
                    const img = new Image();
                    img.onload = () => withTimeout(img.decode().catch(() => {}), 300).then(resolve);
                    img.onerror = resolve;
                    img.src = src;
                }), 4000);
            }
            api.refresh(list, Math.max(0, list.indexOf(it)));
        },
        // Список сменился (скрыли, повернули, удалили): пересобрать на месте, без анимации и новой записи в истории.
        refresh(list, at = view.index) {
            if (!list.length) { view.pswp?.close(); return; }
            view.items = list;
            const old = view.pswp;
            view.pswp = null;
            at = Math.min(Math.max(0, at), list.length - 1);
            view.index = at;
            probe(list[at].thumb || list[at].src, list[at].el).then(() => {
                old?.destroy();
                build(list, at, false);
                around(at);
            });
        },
    };
    current = api;
    // Esc закрывает просмотр сам (keydown PhotoSwipe), окну закрываться нечего.
    view.host = Object.assign(document.createElement('dialog'), { className: 'lightbox' });
    view.host.addEventListener('cancel', (e) => e.preventDefault());
    document.body.append(view.host);
    view.host.showModal();
    document.body.classList.add('viewer-open');
    remember();
    build(items, index, true);
    around(index);
    return api;
}
