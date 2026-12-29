// Возврат на экран: свежесть снимка, прокрутка, сборка после выкладки.
import { why as reloadWhy } from '../reload-guard';
import * as Turbo from '@hotwired/turbo';
import { onHide, onResume, RESUME } from '../lib/resume';
import { pullToRefresh } from '../lib/pull';
import { scrollTop, scrollToY } from '../lib/scroller';
import { setAddress } from '../lib/address';

// Снимок «назад» старше 2 мин и возврат из фона дольше минуты — тихий replace:
// морф на месте с сохранением прокрутки, заодно свежие csrf-token и темы live.
// 2 мин, а не 10 с: карточки и так живут по Mercure, а открыть ТС, почитать и вернуться — не повод
// перерисовывать весь список заново («Назад» должен быть мгновенным).
// Только на списках и не под руками: открытая шторка или правка формы — не трогаем. Догруженная лента — тоже (ответ
// принёс бы одну первую порцию). Другой экран, оставленный надолго (больше 10 мин, на ночь), — тоже перечитывается.
// Ими же «потянуть вниз» (lib/pull.js): тянуть можно везде, где не под руками.
// Снимок страницы для «Назад» Turbo делает копией (`cloneNode`), а Chrome у отсоединённой копии качает все ленивые
// картинки сразу: уход из каталога тянул 550 кадров, которых никто не увидит (аудит 20.10.2026). Перед снимком у ещё не
// загруженных ленивых картинок адрес уходит в data-, на показе снимка возвращается — дальше они ленивые, как были.
export function lazyInSnapshot() {
    document.addEventListener('turbo:before-cache', () => {
        for (const img of document.querySelectorAll('img[loading="lazy"]')) {
            if (img.complete && img.naturalWidth) continue;
            if (img.hasAttribute('srcset')) { img.dataset.lazySrcset = img.getAttribute('srcset'); img.removeAttribute('srcset'); }
            if (img.hasAttribute('src')) { img.dataset.lazySrc = img.getAttribute('src'); img.removeAttribute('src'); }
        }
    });
    const back = () => {
        for (const img of document.querySelectorAll('img[data-lazy-src], img[data-lazy-srcset]')) {
            if (img.dataset.lazySrcset) img.setAttribute('srcset', img.dataset.lazySrcset);
            if (img.dataset.lazySrc) img.setAttribute('src', img.dataset.lazySrc);
            delete img.dataset.lazySrc; delete img.dataset.lazySrcset;
        }
    };
    document.addEventListener('turbo:render', back);
    document.addEventListener('turbo:load', back);
}

// «Назад» возвращает и прокрутку вбок: снимок Turbo копирует разметку, а scrollLeft лент плиток, широких таблиц, пилюль
// и кадров плитки в копию не переходит — полки сайта вставали к началу. Порядок лент на странице — ключ.
export function keepSideScroll() {
    const SIDE = '.cards-shelf, .table-box, .pills, .card-strip';
    const saved = new Map();
    let restore = false;
    // Адрес снимка — свой: на «Назад» location уже новый, когда Turbo снимает уходящую страницу.
    let shown = location.href;
    // Где стоит лента — пишется, когда её листают (18.11.2026): чтение `scrollLeft` у всех лент перед снимком было
    // принудительной раскладкой уходящей страницы — около 100 мс на телефоне на каждом переходе.
    const moved = new WeakMap();
    addEventListener('scroll', (e) => { if (e.target.nodeType === 1 && e.target.matches(SIDE)) moved.set(e.target, e.target.scrollLeft); }, { capture: true, passive: true });
    document.addEventListener('turbo:before-cache', () => {
        const at = [...document.querySelectorAll(SIDE)].map((el) => moved.get(el) ?? 0);
        if (at.some(Boolean)) saved.set(shown, at); else saved.delete(shown);
    });
    document.addEventListener('turbo:visit', (e) => { restore = e.detail.action === 'restore'; });
    document.addEventListener('turbo:load', () => {
        shown = location.href;
        const at = restore ? saved.get(location.href) : null;
        restore = false;
        if (!at) return;
        document.querySelectorAll(SIDE).forEach((el, i) => { if (at[i]) el.scrollTo({ left: at[i], behavior: 'instant' }); });
    });
}

// Запуск с иконки: адрес из манифеста несёт метку `app=1` (сервер по ней ставит cookie «установлено» и рисует страницу
// сразу, без редиректа — `MarkInstalled`). В адресе она не нужна: память раздела и «Назад» живут под чистым адресом.
export function cleanLaunchAddress() {
    const clean = () => {
        const url = new URL(location.href);
        if (url.searchParams.get('app') !== '1') return;
        url.searchParams.delete('app');
        setAddress(url);
    };
    document.addEventListener('turbo:load', clean);
}

export function freshness() {
    const cachedAt = new Map();
    let action = null;
    const calm = () => !document.querySelector('form[data-dirty], dialog:modal, [data-controller~="endless"][data-extended]')
        && !document.activeElement?.matches('input, textarea, select, [contenteditable]');
    const quiet = () => document.querySelector('.cards, [data-list], [data-fresh-on-back]') && calm();
    // Метка — чтобы net.js не перечитывал токен отдельным запросом: его принесёт этот же ответ.
    // Следующим тактом, а не прямо в обработчике `turbo:load`: визит, начатый в нём, Turbo тут же забывает (навигатор,
    // закончив прежний, стирает ссылку на текущий), и следующий переход не мог его отменить — перечитывание доезжало
    // и рисовало покинутый раздел поверх нового (18.11.2026, «застревает в разделе», `lib/visit-guard.js`). За такт человек
    // мог уйти — перечитываем только тот экран, для которого решили.
    const refresh = () => {
        const url = location.href;
        setTimeout(() => {
            if (location.href !== url || Turbo.navigator.currentVisit) return;
            window.xcarRefreshedAt = Date.now();
            // Как живое обновление: пришло под нажатие — уступит ему (`live.js`).
            Turbo.session.refresh(url);
        }, 0);
    };
    // Адрес снимка — свой: на «Назад» location уже прежний, когда Turbo снимает уходящую страницу, и время ложилось
    // не той странице (возвращённый список всегда казался свежим).
    let shown = location.href;
    // Окно строки и догруженные строки меняют адрес без визита (`lib/address.js`) — снимок ляжет под новым.
    document.addEventListener('address:change', (event) => { shown = event.detail.url; });
    document.addEventListener('turbo:before-cache', () => cachedAt.set(shown, Date.now()));
    document.addEventListener('turbo:visit', (event) => { action = event.detail.action; });
    document.addEventListener('turbo:load', () => {
        shown = location.href;
        // Лента уведомлений и список чатов — сразу: точки «не прочитано» в снимке остались от времени до прочтения.
        const stale = document.querySelector('[data-fresh-on-back]') || Date.now() - (cachedAt.get(location.href) ?? Date.now()) > 120_000;
        if (action === 'restore' && stale && quiet()) refresh();
        action = null;
    });
    onResume((away) => { if ((away > 60_000 && quiet()) || (away > 600_000 && calm())) refresh(); }, RESUME.page);
    pullToRefresh(refresh, () => !document.querySelector('form[data-dirty], dialog:modal')
        && !document.activeElement?.matches('input, textarea, select, [contenteditable]'));
}

// Приложение выгрузили из фона и открыли заново — страница грузится с нуля, а
// человек стоял на тридцатой карточке. Позиция пишется при уходе в фон и
// возвращается только на полной загрузке того же адреса, если ей меньше получаса.
export function relaunchScroll() {
    const key = () => 'scroll:' + location.href;
    const save = () => { try { localStorage.setItem(key(), JSON.stringify({ y: scrollTop(), at: Date.now() })); } catch {} };
    onHide(save);
    window.addEventListener('pagehide', save);
    const nav = performance.getEntriesByType('navigation')[0];
    // back_forward — «Назад» браузера на страницу, загруженную целиком (пришли в чат по пушу и вернулись): окно браузер
    // вернул бы сам, а листается у нас #scroller.
    if (!['navigate', 'reload', 'back_forward'].includes(nav?.type)) return;
    try {
        const saved = JSON.parse(localStorage.getItem(key()) || 'null');
        if (saved && Date.now() - saved.at < 30 * 60 * 1000 && saved.y > 0) requestAnimationFrame(() => scrollToY(saved.y));
        for (const k of Object.keys(localStorage)) {
            if (!k.startsWith('scroll:') && !k.startsWith('draft:')) continue;
            const at = JSON.parse(localStorage.getItem(k) || '{}').at ?? 0;
            if (Date.now() - at > 24 * 3600 * 1000) localStorage.removeItem(k);
        }
    } catch {}
}

// Экран из кэша воркера (запуск с иконки) старше 5 с — тихий replace-morph:
// свежие карточки, csrf-token, темы live; выход — воркер забывает экраны.
// Экран из кэша — прошлой сборки, а свежий уже другой (21.10.2026, Макаров и Тужиков: после выкладки «Предложения» на
// iPhone перезагружались по кругу, а брошенные запросы по 1 МБ висели на сервере до 500): Turbo сам перезагрузил бы
// страницу, но воркер снова отдал бы ту же старую копию — запись свежей не успевала. Копия этой страницы стирается из
// кэша воркера до перезагрузки, и она приходит из сети.
function freshBuild() {
    const mine = document.querySelector('meta[name="build"]')?.content;
    const here = location.pathname + location.search;
    const check = async (event) => {
        const response = event.detail.fetchResponse?.response;
        const url = response ? new URL(response.url) : null;
        if (!url || url.pathname + url.search !== here) return;
        document.removeEventListener('turbo:before-fetch-response', check);
        const build = response.headers.get('X-Build');
        if (!mine || !build || build === mine) return;
        event.preventDefault();
        try {
            for (const key of await caches.keys()) if (key.startsWith('pages-')) await (await caches.open(key)).delete(location.href);
        } catch {}
        reloadWhy('build');
        location.reload();
    };
    document.addEventListener('turbo:before-fetch-response', check);
}

export function stalePage() {
    const nav = performance.getEntriesByType('navigation')[0];
    if (['navigate', 'reload'].includes(nav?.type) && !window.reloadStorm) {
        const at = Number(document.querySelector('meta[name="rendered-at"]')?.content || 0) * 1000;
        if (at && Date.now() - at > 5_000 && navigator.onLine !== false) {
            setTimeout(() => { window.xcarRefreshedAt = Date.now(); freshBuild(); Turbo.visit(location.href, { action: 'replace' }); }, 300);
        }
    }
    document.addEventListener('turbo:submit-start', (event) => {
        if (new URL(event.target.action, location.href).pathname === '/logout') navigator.serviceWorker?.controller?.postMessage({ forgetPages: true });
    });
    // На одном телефоне сменился человек (вошёл другой без явного выхода, истекла
    // сессия) — экраны прежнего из кэша воркера не должны всплыть первым кадром.
    const watchUser = () => {
        const id = document.querySelector('meta[name="user-id"]')?.content || '';
        let last = null;
        try { last = localStorage.getItem('xcar.user'); localStorage.setItem('xcar.user', id); } catch { return; }
        if (last !== null && last !== id) navigator.serviceWorker?.controller?.postMessage({ forgetPages: true });
    };
    document.addEventListener('turbo:load', watchUser);
}
