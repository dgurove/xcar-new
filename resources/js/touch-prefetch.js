// Turbo подгружает страницу по ссылке при наведении. На телефоне наведения
// нет, а tap на iOS даёт mouseenter и click почти одновременно — 100 мс
// задержки Turbo не успевают. Поэтому запрос уходит на touchstart, пока палец
// ещё на экране (после 70 мс без движения), а Turbo при переходе забирает уже
// идущий ответ. Начало прокрутки по ссылке — не тап: запрос не уходит или отменяется.
// Штатный hover-префетч на телефоне глушится (эмулированный mouseenter давал
// второй запрос). Соседи по списку (rel=prev/next) подгружаются заранее.
import { fetch as turboFetch } from '@hotwired/turbo';

const TTL = 10_000;
const pending = new Map();
// Замок менеджера: загруженное заранее под окном лежать не должно.
document.addEventListener('lock:freeze', () => pending.clear());

function visited(href) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    try { navigator.sendBeacon?.('/live/visited', new Blob([JSON.stringify({ _token: token, url: href })], { type: 'application/json' })); } catch {}
}

export function prefetch(href, ttl = TTL) {
    const url = new URL(href, location.href);
    const hit = pending.get(url.href);
    if (hit && Date.now() - hit.at < ttl) return hit;
    if (navigator.onLine === false || navigator.connection?.saveData) return null;
    const controller = new AbortController();
    const response = turboFetch(url.href, {
        credentials: 'same-origin',
        redirect: 'follow',
        signal: controller.signal,
        headers: { Accept: 'text/html, application/xhtml+xml', 'X-Sec-Purpose': 'prefetch' },
    });
    const entry = { response, at: Date.now(), controller };
    pending.set(url.href, entry);
    response.catch(() => pending.delete(url.href));
    setTimeout(() => { if (pending.get(url.href) === entry) pending.delete(url.href); }, ttl);
    return entry;
}

export function touchPrefetch() {
    // Касание — ещё не тап: запрос уходит, если палец 70 мс стоит на месте (или отпущен раньше — быстрый тап),
    // а не на каждое касание карточки при прокрутке ленты: те запросы сервер всё равно рисовал до конца.
    let touch = null;
    const start = () => {
        if (!touch || touch.entry) return;
        clearTimeout(touch.timer);
        touch.entry = prefetch(touch.href);
    };

    // Касание, остановившее инерцию прокрутки, — не тап: страница не предзагружается.
    let scrolledAt = 0;
    addEventListener('scroll', () => { scrolledAt = performance.now(); }, { capture: true, passive: true });
    document.addEventListener('touchstart', (event) => {
        const link = event.target.closest?.('a[href]');
        if (!link || !prefetchable(link) || performance.now() - scrolledAt < 150) { touch = null; return; }
        // Касание у самого края — это жест «назад» iOS, а не тап по карточке.
        const t = event.touches[0];
        if (t.clientX < 24 || t.clientX > innerWidth - 24) { touch = null; return; }
        touch = { href: link.href, x: t.clientX, y: t.clientY, entry: null };
        touch.timer = setTimeout(start, 70);
    }, { capture: true, passive: true });

    document.addEventListener('touchmove', (event) => {
        if (!touch) return;
        const t = event.touches[0];
        if (Math.hypot(t.clientX - touch.x, t.clientY - touch.y) <= 10) return;
        // Это прокрутка: не начатый запрос не начинаем, начатый — отменяем.
        clearTimeout(touch.timer);
        if (touch.entry && Date.now() - touch.entry.at < 300) touch.entry.controller.abort();
        touch = null;
    }, { capture: true, passive: true });

    document.addEventListener('touchend', start, { capture: true, passive: true });

    document.addEventListener('turbo:before-fetch-request', (event) => {
        const { fetchOptions, url } = event.detail;
        // Готовый ответ — только переходу страницы: у запроса фрейма свой заголовок, предзагрузка шла без него.
        if (fetchOptions.method !== 'GET' || event.target.tagName === 'FORM' || event.target.tagName === 'TURBO-FRAME') return;
        const hit = pending.get(url.href);
        pending.delete(url.href);
        if (hit && Date.now() - hit.at < TTL && !hit.controller.signal.aborted) {
            event.detail.fetchRequest = { response: hit.response };
            // Ответ собран как предзагрузка — сервер ничего не отметил. Переход пошёл: сообщаем, что страницу открыли
            // (уведомления о ней, «Просмотрено» у предложения — `VisitedController`).
            visited(url.href);
        }
    }, true);

    if (matchMedia('(hover: none)').matches) {
        document.addEventListener('turbo:before-prefetch', (event) => event.preventDefault());
    }
    // Мышь стоит, а под ней едут ссылки (прокрутка колесом) — это не наведение: страницу заранее не грузим (30.10.2026,
    // при прокрутке уходили запросы за каждой проехавшей ссылкой).
    document.addEventListener('turbo:before-prefetch', (event) => {
        const link = event.target.closest?.('a[href]');
        if (performance.now() - scrolledAt < 250 || link && goesBack(link)) event.preventDefault();
    });
    // После сторожа прокрутки: отменённое им наша память тоже не грузит.
    if (!matchMedia('(hover: none)').matches) hoverPrefetch();

    // Стрелки к соседям на странице ТС — ответ уже в руках к моменту тапа. Постраничку списка — нет: это целая
    // следующая страница карточек на каждый показ, а листают её редко.
    document.addEventListener('turbo:load', () => setTimeout(() => {
        document.querySelectorAll('a[rel="prev"], a[rel="next"]').forEach((a) => !a.closest('[data-pages]') && prefetchable(a) && prefetch(a.href, 60_000));
    }, 800));
}

// Наведение мышью грузит страницу заранее нашей памятью, а не Turbo: у Turbo место одно, и мышь между двумя ссылками на
// машины (лента уведомлений, строки чатов) грузила их по кругу (18.12.2026, прод: 241 предзагрузка окна машины за день у
// одного человека, по 1,5–2 с сервера каждая, две трети не открыли). Здесь ответ держится 10 с для перехода, а та же ссылка
// второй раз не грузится полминуты: нажали позже — обычный переход.
const HOVER_DELAY = 100;
const HOVER_AGAIN = 30_000;
const hovered = new Map();

function hoverPrefetch() {
    document.addEventListener('turbo:before-prefetch', (event) => {
        if (event.defaultPrevented) return;
        event.preventDefault();
        const link = event.target.closest?.('a[href]');
        if (!link || !prefetchable(link)) return;
        const url = new URL(link.href, location.href).href;
        if (Date.now() - (hovered.get(url) ?? -Infinity) < HOVER_AGAIN) return;
        const timer = setTimeout(() => {
            link.removeEventListener('mouseleave', leave);
            hovered.set(url, Date.now());
            prefetch(url);
        }, HOVER_DELAY);
        const leave = () => clearTimeout(timer);
        link.addEventListener('mouseleave', leave, { once: true });
    });
    // Своё действие меняет страницы — загруженное заранее уже не то.
    document.addEventListener('turbo:submit-end', () => { hovered.clear(); pending.clear(); });
}

// «‹» шапки при живой истории — шаг назад по ней (`back_controller`): экран встанет из снимка, а ссылка под кнопкой
// (корень раздела) не понадобится. Её предзагрузка по касанию на каждое «назад» стоила серверу целого списка — самой
// тяжёлой страницы сайта (18.11.2026: на проде 51 такая за вечер, по 0,5 с и 62 запроса каждая).
const goesBack = (link) => link.matches('[data-controller~="back"]') && (window.navigation?.canGoBack ?? history.length > 1) && !!history.state?.turbo;

export function prefetchable(link) {
    if (link.origin !== location.origin) return false;
    if (link.hasAttribute('download') || link.target?.startsWith('_')) return false;
    if (link.closest('[data-turbo="false"], [data-turbo-prefetch="false"], [data-turbo-method], [data-turbo-frame]')) return false;
    // Ссылка внутри фрейма грузит фрейм, а предзагрузка уходит без `Turbo-Frame` — сервер отвечает страницей или редиректом
    // на неё, и нажатие получало ответ без фрейма: «Не получилось» (04.11.2026, «Ответить» в окне писем у Сергея на
    // парковке — только с телефона, мышью предзагрузки по касанию нет). Фрейм с `target="_top"` — переход страницы.
    const frame = link.closest('turbo-frame');
    if (frame && frame.getAttribute('target') !== '_top') return false;
    // Таб таб-бара открывает запомненный экран раздела (tabbar_controller), а не свой href — предзагрузка ушла бы мимо.
    if (link.closest('#tabbar')) return false;
    if (goesBack(link)) return false;
    if (link.href === location.href || link.hash && link.pathname === location.pathname) return false;
    if (document.querySelector('meta[name="turbo-prefetch"][content="false"]')) return false;
    return true;
}
