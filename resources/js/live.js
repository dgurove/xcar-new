import * as Turbo from '@hotwired/turbo';
import { markDirty } from './lib/sections';
import { canceled } from './lib/visit-guard';
import { sending } from './lib/sending';
import { onResume, RESUME } from './lib/resume';
import { scrollTop, scrollToY } from './lib/scroller';
import { visible } from './lib/visible';
import { setBadge } from './lib/numeric-text';
import { ask, pauseAfter, whenConnected } from './lib/calm';


// Живые обновления — один EventSource на весь сеанс, а не на каждую страницу:
// Turbo меняет тело, а соединение живёт в модуле; темы перечитываются на
// turbo:load (к этому моменту head уже слит) и пересоздают соединение только
// после входа или выхода. Пропущенное за время переподключения хаб отдаёт по
// lastEventID. Cookie подписчика истекла (401 — источник закрыт навсегда) —
// любой GET её переиздаёт, дальше открываем заново с нарастающей паузой.
// По каналу приходит только событие; за содержимым идём на сервер:
//   card    {number, only} — плитка оффера в каталоге: заменить или добавить; only (правка машины) — только заменить
//   refresh {paths, request, surface} — если открыта одна из страниц, перечитать её (morph); request — запрос Turbo, из
//           которого пришла правка: у её автора Turbo его помнит и второй раз страницу не перечитывает
//   rows    {paths: {путь: [ключи]}, request, surface} — в открытом списке перечитать только эти строки (data-detail-key):
//           тот же адрес с заголовком X-Live-Rows (`Live\Rows`), строки, числа пилюль и таб-бара — из ответа (patch)
//           surface (тема `staff` / `park`) — пути того хоста: на другом (админ на сайте, где `/offers` — каталог) — мимо
//   notice  {id, subject, important, sound, surface, html} — карточка уведомления (banner_controller, window.notify)
//   notices-read {subjects} — объекты открыли: их карточки закрываются
//   toast   {message, href} — прежний вид, пока в очереди события старой выкладки
//   badges           — счётчики таб-бара
//   files   {car} — ход файлов машины шагнул (`Cars\Progress`): live:files для attach_controller;
//   chat    {chat, seq, author, from, text, href, banner} — live:chat на document для chat_controller;
//           если ни одна лента этого чата не на экране (handled) и это не своё — карточка banner
//   chat-edit / chat-read / chat-typing {chat, ...} — тем же путём, без тоста
//   chat-row {chat, paths} — строка списка чатов поменялась (сообщение, правка, прочтение): live:chat-row для
//           split_controller (одна строка по `{base}/rows?ids=` на своё место), раздел не на экране — `markDirty(paths)`
//   telegram {state} — live:telegram для telegram_controller: чат привязан, вход подтверждён или отклонён
//   offers-bot / whatsapp {state: linked} — live:offers-bot / live:whatsapp для offers_feed_controller: подписка встала
//   scan {candidate} — live:scan для scan_controller: «✨ Распознать» прочитал файл или закончил
//   release {at} — идёт выкладка (at — когда объявили, мс сервера), сайт на полминуты пропадёт: live:release для заставки (lib/updating.js)
//   lots {count, cars} — новые лоты Мигторга заведены черновиками: live:lots для lots_island_controller
//   tg-chat / tg-chat-edit {chat, seq} — переписка бота (админам): live:tg-chat* для той же ленты chat_controller
//   lock {state} — замок менеджера (lock_controller): approved / denied — кнопка под кодом в боте, kicked — вошли с другого
//           устройства. live:retopic {topics} от замка — пересоздать поток: '' — закрыть (заморозка), иначе — с новым
//           пропуском (после подтверждения у cookie хаба новый срок)
let source = null;
let topics = '';
let mutatedAt = 0;
let restoredNow = false;
const leftAt = new Map();
let lastEventId = '';
let attempts = 0;
let opening = 0;
let timer = null;
let openedAt = 0;

// Канал живой — страницам не нужно опрашивать сервер самим (чат).
export const liveOpen = () => source?.readyState === EventSource.OPEN;

export function live() {
    document.addEventListener('turbo:load', retopic);
    // «Назад» показывает снимок из кэша Turbo — с теми бейджами, что были до прочтения: перечитываем.
    let restoring = false;
    document.addEventListener('turbo:visit', (e) => { restoring = e.detail.action === 'restore'; });
    document.addEventListener('turbo:load', () => { if (restoring) badges(); restoring = false; });
    // Бейджи при возврате — только после паузы дольше 30 с: переключились на секунду в другое приложение — не повод.
    onResume((away) => {
        if (source?.readyState === EventSource.CLOSED) reopen(0);
        else if (source && away > 30_000) badges();
    }, RESUME.live);
    window.addEventListener('online', () => source?.readyState === EventSource.CLOSED && reopen(0));
    // Человек что-то печатает — refresh от хаба страницу под руками не дёргает.
    // GET-форма (лупа, фильтр) — не правка: её флаг держал бы живые обновления списка до ухода со страницы. Галочки выбора
    // строк (`data-pick-target`, форма `data-live-select` — «Оцененные», «Публикация») — тоже не правка: одна отмеченная и
    // снятая галочка замораживала живые обновления до перезагрузки (18.10.2026, «висит в „Оцененных“, пока не обновят»).
    document.addEventListener('input', (e) => {
        const form = e.target.form;
        if (!form || form.method.toLowerCase() === 'get' || form.hasAttribute('data-live-select') || e.target.matches?.('[data-pick-target]')) return;
        form.dataset.dirty = '1';
    });
    // Форма ушла — правки в ней больше нет (её карточку перерисует ответ, а морф страницы метку не снимает). Свою строку
    // перечитать здесь же: своё событие `rows` автор пропускает (`rows` ниже), а ответ карточки строку из вкладки убирает
    // не везде — строка, уехавшая в другую вкладку, висела до перезагрузки.
    document.addEventListener('turbo:submit-end', (e) => {
        if (!e.detail.success) return;
        const form = e.target;
        if (!form.matches?.('[data-controller~="save-bar"]')) delete form.dataset.dirty;
        if ((form.method || '').toLowerCase() === 'get') return;
        mutatedAt = performance.now();
        // Форма, чей ответ сам дочитывает строку и окно (`data-own-fresh`: окно денег и «Кому платит», поток `deal-fresh`), —
        // второй раз не тянем.
        if (form.hasAttribute('data-own-fresh')) return;
        // Форма карточки строки (или с `data-live-rows="ключ,ключ"`) — её строка: осталась во вкладке — свежая, ушла —
        // убирается, с числом группы и пилюль (`patch`).
        // Форма в окне поверх открытой карточки (приём и выдача парковки, письма) — про ту же строку.
        const frame = form.closest('turbo-frame#detail') || (form.closest('dialog') && document.querySelector('turbo-frame#detail'));
        const peek = frame && (frame.querySelector('.detail-card')?.dataset.peek || new URL(frame.src || location.href, location.href).searchParams.get('peek'));
        const keys = [...(form.dataset.liveRows || '').split(','), peek].filter(Boolean);
        if (keys.length) refreshOwn(keys);
    });
    // «Назад» на список показывает снимок Turbo, снятый до правки в редакторе, — его перечитываем. Адрес снимка — свой (как
    // `freshness` в core/fresh.js): когда Turbo снимает уходящую страницу, location уже новый, и при «Назад» время ухода ложилось
    // на страницу назначения — правка до этого момента считалась «старше снимка», перечитывания не было.
    let shownUrl = location.href;
    document.addEventListener('address:change', (e) => { shownUrl = e.detail.url; });
    document.addEventListener('turbo:before-cache', () => { leftAt.set(shownUrl, performance.now()); });
    document.addEventListener('turbo:load', () => {
        shownUrl = location.href;
        if (restoredNow && mutatedAt > (leftAt.get(location.href) ?? 0)) refreshPage();
        restoredNow = false;
    });
    document.addEventListener('turbo:visit', (e) => { restoredNow = e.detail.action === 'restore'; });
    document.addEventListener('live:retopic', (e) => {
        topics = e.detail?.topics || '';
        clearTimeout(timer);
        source?.close();
        source = null;
        if (!topics) lastEventId = '';
        open();
    });
    retopic();
}

function retopic() {
    const next = document.querySelector('meta[name="mercure-topics"]')?.content || '';
    if (next === topics && source) return;
    topics = next;
    source?.close();
    source = null;
    lastEventId = '';
    open();
}

// Поток — после первого ответа сервера, а не отдельным соединением рядом с ним (`lib/calm.js`). Пока ждали, могли сменить
// темы или закрыть поток — открывает только последний вызов.
async function open() {
    const hub = document.querySelector('meta[name="mercure-hub"]')?.content;
    const mine = ++opening;
    // Экран «Сервер не отвечает» спрашивает `/up` сам, поток рядом с ним — лишнее соединение.
    if (!hub || !topics || typeof EventSource === 'undefined' || document.getElementById('offline-why')) return;
    await whenConnected();
    if (mine !== opening) return;
    source?.close();
    const url = new URL(hub, location.origin);
    topics.split(',').filter(Boolean).forEach((t) => url.searchParams.append('topic', t));
    if (lastEventId) url.searchParams.set('lastEventID', lastEventId);
    source = new EventSource(url, { withCredentials: true });
    const on = (name, handler) => source.addEventListener(name, (e) => { lastEventId = e.lastEventId || lastEventId; handler(JSON.parse(e.data || '{}')); });
    on('card', card);
    on('refresh', here(refresh));
    on('rows', here(rows));
    on('toast', ({ message, href }) => window.toast?.(message, href ? { href } : undefined));
    on('notice', (detail) => window.notify?.(detail));
    on('notices-read', ({ subjects }) => window.noticesRead?.(subjects));
    on('badges', badges);
    on('chat', chat);
    on('chat-row', (detail) => { markDirty(detail.paths); document.dispatchEvent(new CustomEvent('live:chat-row', { detail })); });
    ['telegram', 'offers-bot', 'whatsapp', 'scan', 'lock', 'files', 'lots', 'mail-sent', 'release'].forEach((name) => on(name, (detail) => document.dispatchEvent(new CustomEvent(`live:${name}`, { detail }))));
    ['chat-edit', 'chat-read', 'chat-typing', 'tg-chat', 'tg-chat-edit'].forEach((name) => on(name, (detail) => document.dispatchEvent(new CustomEvent(`live:${name}`, { detail }))));
    source.onopen = () => {
        document.documentElement.removeAttribute('data-net');
        if (openedAt) badges();
        openedAt = Date.now();
        attempts = 0;
    };
    // Сам браузер переподключал бы поток каждые ~3 с без конца (22.12.2026: такие повторы продлевали заморозку у МегаФона и
    // Билайна) — закрываем и открываем заново своей паузой.
    const current = source;
    source.onerror = () => {
        current.close();
        if (current !== source) return;
        reopen();
        setTimeout(() => source?.readyState === EventSource.CLOSED && document.documentElement.setAttribute('data-net', 'reconnecting'), 2000);
    };
}

async function reopen(delay) {
    clearTimeout(timer);
    delay ??= pauseAfter(false, ++attempts);
    const mine = ++opening;
    timer = setTimeout(async () => {
        // Срок длинный: занятый сервер отвечает до 15 с, и это не молчание.
        const { response, silent } = await ask('/live/badges', { headers: { Accept: 'text/vnd.turbo-stream.html' } }, 16_000);
        if (mine !== opening) return;
        if (!response) { reopen(pauseAfter(silent, ++attempts)); return; }
        open();
    }, delay);
}

// Сообщение чата: лента на экране забирает его сама (ставит handled), иначе — карточка уведомления.
function chat(detail) {
    document.dispatchEvent(new CustomEvent('live:chat', { detail }));
    if (detail.handled || !detail.from || String(detail.author) === document.querySelector('meta[name="user-id"]')?.content) return;
    if (detail.banner && window.notify) window.notify(detail.banner);
    else window.toast?.(`${detail.from}: ${detail.text}`, detail.href ? { href: detail.href } : undefined);
}

// Плитки копятся и спрашиваются пачкой (18.11.2026): каждое событие `card` уходило своим запросом сразу, у каждого
// открытого каталога — публикация пачкой из N машин при M менеджерах была N×M запросов в одну секунду на двух ядрах.
// Теперь одно окно на каталог: первое событие ждёт 0,4–1,2 с (у каждого своя пауза — запросы разных людей не встают
// стеной), остальные за это время едут с ним одним запросом `/offers/cards`.
let cardsDue = new Map(); // номер → only
let cardsTimer = 0;
function card({ number, only }) {
    // Каталог и галерея, которых нет на экране, узнают о плитке при возврате: их снимок иначе жил до двух минут.
    markDirty(['/offers', '/gallery']);
    const present = !!document.getElementById(`offer-${number}`);
    if (!present && (!document.getElementById('catalog') || only)) return;
    cardsDue.set(Number(number), !!only);
    cardsTimer ||= setTimeout(cards, 400 + Math.random() * 800);
}

async function cards() {
    cardsTimer = 0;
    const due = cardsDue;
    cardsDue = new Map();
    const list = document.getElementById('catalog');
    // Экран сменился, пока ждали: спрашиваем только то, что ещё касается этой страницы.
    const numbers = [...due.keys()].filter((n) => document.getElementById(`offer-${n}`) || (list && !due.get(n)));
    if (!numbers.length || document.visibilityState !== 'visible') return;
    const present = numbers.filter((n) => document.getElementById(`offer-${n}`));
    const r = await fetch(`/offers/cards?n=${numbers.join(',')}&present=${present.join(',')}&list=${list?.dataset.list || ''}`, { headers: { Accept: 'text/vnd.turbo-stream.html' } });
    if (!r.ok) return;
    const box = document.createElement('template');
    box.innerHTML = await r.text();
    for (const stream of box.content.querySelectorAll('turbo-stream')) {
        // Новая плитка въезжает наверх, только если человек стоит в начале списка, а список — новыми сверху: иначе
        // (по сроку, с подписями пачек, таблицей) он получит N новых под кнопкой, а не плитку не на своём месте.
        if (stream.getAttribute('action') === 'prepend' && (list?.dataset.prepend === 'false' || scrollTop() > 200 || location.search)) { pending(); continue; }
        Turbo.renderStreamMessage(stream.outerHTML);
    }
    if (document.querySelector('#catalog .card, #catalog tr')) document.getElementById('catalog-empty')?.remove();
}

function pending() {
    let pill = document.getElementById('live-pending');
    if (!pill) {
        pill = document.createElement('button');
        pill.id = 'live-pending';
        pill.type = 'button';
        pill.className = 'btn btn-s btn-accent fixed left-1/2 z-40 -translate-x-1/2 shadow-(--shadow-drop)';
        pill.style.top = 'calc(var(--header-edge) + .75rem)';
        pill.dataset.count = '0';
        pill.dataset.turboTemporary = '';
        // Новыми сверху — морф на месте с фильтрами, новое сверху. По сроку новое встаёт в свою пачку, а не наверх: ведём
        // на пилюлю «Новые за 12ч».
        pill.addEventListener('click', () => {
            const url = new URL(location.href);
            if (document.getElementById('catalog')?.dataset.prepend === 'false') { url.searchParams.set('view', 'fresh'); url.searchParams.delete('page'); }
            Turbo.visit(url.toString(), { action: 'replace' });
            scrollToY(0, 'smooth');
        });
        document.body.appendChild(pill);
    }
    pill.dataset.count = String(Number(pill.dataset.count) + 1);
    pill.textContent = `Показать новые ${pill.dataset.count}`;
}

// Событие с путями чужого хоста пропускаем: адреса совпадают, а страницы разные (`Publisher::send`).
const here = (handler) => (data) => (!data.surface || document.body.classList.contains(`surface-${data.surface}`)) && handler(data);

function refresh({ paths, request }) {
    // Раздел, которого нет на экране, перечитается, когда в него вернутся (`lib/sections.js`).
    markDirty(paths);
    if (paths?.includes(location.pathname)) refreshPage(request);
    // Окно писем на любой странице (02.11.2026: Андрей отправил письмо страховой, оно ушло через 3 с, а окно так и стояло
    // «В очереди»): в окне ветка, письма предложения или ТС — узнаём по ссылкам на эту ветку (`/work/mail/{t}/…`), письмо
    // ушло или не ушло — фрейм перечитывается сам. Открытый редактор ответа не трогаем — набранное не теряется.
    const frame = document.querySelector('turbo-frame#letters-frame[src]');
    if (frame && paths?.some((p) => frame.querySelector(`[href^="${p}/"], [action^="${p}/"]`))
        && !frame.querySelector('form textarea, form trix-editor, form [contenteditable], form[data-dirty]')) frame.reload();
}

// Правка своей формой: автор свою строку уже получил ответом (потоки карточки) — как refresh, второй раз не тянем.
function rows({ paths, request }) {
    markDirty(Object.keys(paths ?? {}));
    const keys = paths?.[location.pathname];
    if (!keys?.length || (request && Turbo.session.recentRequests?.has(request))) return;
    refreshRows(keys);
}

// Перечитать открытую страницу морфом (или только строки — refreshRows) — но не под рукой человека (15.10.2026, владелец: «постоянно всё лагает»): пока
// палец на экране или страница едет (и 600 мс после), печатают, ищут, открыта модальная шторка или страница скрыта —
// перечитывание ждёт и потом идёт одно на все пришедшие (раньше такое молча пропадало, а под пальцем морф всей
// страницы дёргал прокрутку). Блок в потоке (sheet--inflow) открыт всегда — мешает только модальная шторка. Зовёт и
// строка заявки по ходу чтения (arrive_controller).
let waiting = null;   // { request } — страница целиком (request пуст, если правок несколько); { keys } — только строки
let waitTimer = null;
let movedAt = 0;
let fingers = 0;
addEventListener('touchstart', (e) => { fingers = e.touches.length; movedAt = performance.now(); }, { capture: true, passive: true });
addEventListener('touchend', (e) => { fingers = e.touches.length; movedAt = performance.now(); }, { capture: true, passive: true });
addEventListener('touchcancel', () => { fingers = 0; }, { capture: true, passive: true });
addEventListener('scroll', () => { movedAt = performance.now(); }, { capture: true, passive: true });
// Ответ морфа пришёл, а человек листает: вставка ждёт, пока палец уйдёт и прокрутка встанет. busy() проверялся только до
// запроса, а ответ тяжёлого списка приходит через 0,3–0,7 с — морф 28 тыс. узлов замораживал телефон на 2,5 с посреди
// жеста (аудит 20.10.2026). Одна дверь для всех морфов страницы: живое `refresh`, таймер на нуле, возврат из фона.
const moving = () => fingers > 0 || performance.now() - movedAt < 600;
// Ответ пришёл под открытое окно или под своё нажатие в пути (28.12.2026, «Взять» оценку «виснет»: морф стирал вопрос про цену) —
// обновление (`session.refresh`, свои визиты форм — нет) не встаёт вовсе, а ставится ждать заново.
const inWay = (visit) => 'method' in (visit?.refresh ?? {}) && (sending() || !!document.querySelector('dialog:modal'));
function putOff(visit) {
    visit.cancel();
    if (Turbo.navigator.currentVisit === visit) delete Turbo.navigator.currentVisit;
    document.documentElement.removeAttribute('aria-busy');
    Turbo.session.adapter?.hideVisitProgressBar?.();
    refreshPage();
}
document.addEventListener('turbo:before-render', (e) => {
    const visit = Turbo.navigator.currentVisit;
    if (e.detail.renderMethod !== 'morph' || !(moving() || inWay(visit))) return;
    e.preventDefault();
    // Пока вставка ждала, человек мог уйти в другой раздел (нажатие таба — тоже «палец на экране»): визит отменён, и
    // его страница поверх нового раздела не встаёт (18.11.2026, «застревает в разделе» — `lib/visit-guard.js`). Отрисовку
    // Turbo всё равно надо отпустить: не отпущенная держала бы все следующие.
    const render = e.detail.render;
    e.detail.render = (...args) => {
        if (canceled(visit)) return undefined;
        return inWay(visit) ? putOff(visit) : render(...args);
    };
    const go = () => (moving() && !canceled(visit) && !inWay(visit) ? setTimeout(go, 250) : e.detail.resume());
    setTimeout(go, inWay(visit) ? 0 : 250);
});
// Вернулись из фона — чуть позже: долгий фон и так перечитывает страницу визитом (core/fresh.js freshness), он идёт первым, а
// ждущее, пришедшее до него, снимет его turbo:load.
onResume(() => { clearTimeout(waitTimer); waitTimer = setTimeout(flush, 120); }, RESUME.queue);
// Новая страница пришла целиком — ждущее до начала её визита ей не нужно; пришедшее, пока она ехала, — нужно: ответ
// собран раньше правки.
let visitAt = 0;
document.addEventListener('turbo:visit', () => { visitAt = performance.now(); });
document.addEventListener('turbo:load', () => {
    if (waiting && waiting.at > visitAt) { flush(); return; }
    waiting = null;
    clearTimeout(waitTimer);
});

// Правят форму, что на экране: в закрытой шторке и в форме выбора галочками правки нет (`data-live-select`).
const editing = () => [...document.querySelectorAll('form[data-dirty]:not([data-live-select])')]
    .some((f) => visible(f) || [...f.elements].some((el) => el.type !== 'hidden' && visible(el)));

// Идёт визит Turbo (aria-busy на <html>) — его ответ придёт и сам решит, нужно ли ждущее.
const visiting = () => document.documentElement.hasAttribute('aria-busy') && performance.now() - visitAt < 10_000;
// modal — открытое окно тоже держит обновление. Свои строки после своей формы окно не ждут (`flush`): строка лежит под
// окном, её не трогают; остальное (палец, прокрутка, набор) ждут как обычно.
const busy = (modal = true) => document.visibilityState !== 'visible'
    || visiting()
    || sending()
    || fingers > 0 || performance.now() - movedAt < 600
    || (modal && editing()) || document.querySelector(modal ? '[data-searching], dialog:modal' : '[data-searching]')
    || (['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName) && (modal || !document.activeElement.closest('dialog')));

export function refreshPage(request) {
    const id = typeof request === 'string' && /^[\w-]+$/.test(request) ? request : null;
    waiting = waiting ? { request: null } : { request: id };
    waiting.at = performance.now();
    flush();
}

// Строки списка по ключу: ждут того же, что и страница, копятся в одну пачку; ждёт страница целиком — она их и покроет.
// own — свои строки после своей формы: карточку их ответ уже нарисовал, фрейм не трогаем.
export function refreshRows(keys, { own = false } = {}) {
    // Ждёт страница целиком — она покроет и эти строки; но со своим запросом Turbo её пропустит, и строки пропали бы:
    // такую делаем обычной.
    if (waiting && !waiting.keys) { waiting.at = performance.now(); waiting.request = null; return; }
    waiting ??= { keys: new Set(), own: true };
    waiting.at = performance.now();
    waiting.own &&= own;
    keys.forEach((k) => waiting.keys.add(String(k)));
    flush();
}

// Строки, что тронула своя форма (карточка, пачка): перечитать сразу, мимо пропуска своего события.
export const refreshOwn = (keys) => refreshRows(keys.filter(Boolean), { own: true });

// Убрать строку по ключу (поток `drop` ответа карточки): как ушедшую при живом обновлении — число группы и итог экрана.
export function dropKey(key) {
    const olds = rowsOf(document, String(key));
    // Плитку в пачке числом не поправить (подписи лент — по всему списку): убрать сразу, числа — страницей целиком.
    if (olds.some((el) => !el.matches('tr'))) { olds.forEach((el) => el.remove()); refreshPage(); return; }
    olds.forEach(dropRow);
    if (olds.length) document.querySelectorAll('[data-shell-count]').forEach((el) => {
        const n = Number(el.textContent.replace(/\D/g, ''));
        if (n) el.textContent = String(Math.max(0, n - olds.length));
    });
}

function flush() {
    clearTimeout(waitTimer);
    if (!waiting) return;
    // Свои строки после своей формы (выдача, приём в окне поверх списка) — сразу: строка лежит под окном, человек её не
    // трогает, а ждать закрытия окна — значит, выданная ТС висит в «На парковке» (30.10.2026, сотрудник парковки).
    if (busy(!(waiting.own && waiting.keys))) { if (document.visibilityState === 'visible') waitTimer = setTimeout(flush, 700); return; }
    const { request, keys, own } = waiting;
    waiting = null;
    if (keys && keys.size <= ROWS_MAX) { patching = patching.then(() => patch([...keys], own)).catch(() => {}); return; }
    // Догруженная лента целиком не перечитывается: ответ — одна первая порция (endless_controller).
    if (document.querySelector('[data-controller~="endless"][data-extended]')) return;
    Turbo.renderStreamMessage(`<turbo-stream action="refresh"${request ? ` request-id="${request}"` : ''}></turbo-stream>`);
}

// Строки перечитываются по одной пачке за раз: ответ прежней не ляжет поверх свежей.
const ROWS_MAX = 40;
let patching = Promise.resolve();
// Лента «Прочитать письма» грузится своим фреймом, в ответе её строк нет — страницу из-за неё целиком не перечитываем.
const ROW_OUT = 'turbo-frame#detail, dialog, .read-letters';
const rowsOf = (root, key) => [...root.querySelectorAll(`[data-detail-key="${CSS.escape(key)}"]`)].filter((el) => !el.closest(ROW_OUT));

// Тот же адрес с заголовком X-Live-Rows: сервер рисует страницу только с этими строками (числа пилюль и итог — настоящие).
// Строка есть и тут, и в ответе — морф одной строки; в ответе её нет — ушла из списка: убрать (и число у её группы);
// в ответе есть, а на экране нет (вошла в список) или раскладка не сошлась — страница целиком, как раньше. Открытая
// карточка той же строки — морфом фрейма из ответа (сторожа detail_controller те же: события Turbo морфа).
async function patch(keys, own = false) {
    const href = location.href;
    const url = new URL(href);
    const card = document.querySelector('turbo-frame#detail .detail-card')?.dataset.peek;
    const withCard = !own && !!card && keys.includes(card);
    if (!withCard) url.searchParams.delete('peek');
    let doc;
    try {
        const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html', 'X-Live-Rows': keys.join(',') } });
        if (r.redirected) return;
        if (!r.ok) { retryLater(keys, own); return; }
        doc = new DOMParser().parseFromString(await r.text(), 'text/html');
    } catch { retryLater(keys, own); return; }
    // Пока шёл ответ, ушли на другую страницу, вкладку или фильтр — он устарел. Открыли другую строку (сменился только
    // ?peek) — список тот же, ответ годен: прежде он выбрасывался, и строка оставалась старой. Взялись за экран — подождём.
    if (listOf(location.href) !== listOf(href)) return;
    if (busy(!own)) { refreshRows(keys, { own }); return; }
    // В ответе строка, которой на экране нет под своим ключом (номер сменился при выходе в галерею или продажу — нашлась по
    // прежнему), — раскладка не та: страница целиком.
    if ([...doc.querySelectorAll('[data-detail-key]')].some((el) => !el.closest(ROW_OUT) && !rowsOf(document, el.dataset.detailKey).length)) { refreshPage(); return; }
    const plan = [];
    for (const key of keys) {
        const olds = rowsOf(document, key), next = rowsOf(doc, key);
        // Строка задачи ушла (`x-task.row`, `data-row-drop`, 13.12.2026): убрать её саму — окно машины видит, что ушла именно его
        // строка, и идёт к следующей (`detail_controller` `follow`; морф страницы переиспользовал бы соседнюю строку), числа групп —
        // страницей следом.
        if (!next.length && olds.length && olds.every((el) => el.matches('[data-row-drop]'))) { olds.forEach((el) => el.remove()); refreshPage(); return; }
        if (next.length ? olds.length !== next.length : olds.some((el) => !el.matches('tr'))) { refreshPage(); return; }
        // Строка сменила группу («Написать поставщику» → «Разобрать ответ», другой слот, другая парковка) — на месте её не
        // поправить: заголовки, числа и порядок групп — страница целиком (27.10.2026: строка стояла под чужим заголовком).
        if (next.some((el, i) => groupOf(el) !== groupOf(olds[i]))) { refreshPage(); return; }
        plan.push([olds, next]);
    }
    let gone = 0;
    for (const [olds, next] of plan) {
        if (next.length) olds.forEach((el, i) => morphRow(el, next[i]));
        else { olds.forEach(dropRow); gone += olds.length; }
    }
    // Числа — до перечитывания: оно может и не пойти (Turbo пропускает его во время визита фрейма), а пилюля «1» у пустой
    // вкладки остаётся враньём.
    syncCounts(doc, gone);
    if (gone && !document.querySelector('[data-detail-key]:not(turbo-frame#detail *)')) { refreshPage(); return; }
    const frame = document.querySelector('turbo-frame#detail'), fresh = withCard && doc.querySelector('turbo-frame#detail');
    if (frame && fresh) Turbo.morphElements(frame, fresh);
    document.dispatchEvent(new CustomEvent('live:rows', { detail: { keys } }));
}

// Адрес списка без открытой строки: смена ?peek — тот же список.
function listOf(href) {
    const u = new URL(href);
    u.searchParams.delete('peek');
    return u.pathname + u.search;
}

// Нет связи или сбой сервера — строки не теряются: ещё раз через 5 с (не чаще).
function retryLater(keys, own) {
    setTimeout(() => refreshRows(keys, { own }), 5000);
}

// Выделение строки знает только адрес (detail_controller), сервер его не рисует — морф его не снимает.
function morphRow(el, next) {
    const selected = el.getAttribute('aria-selected');
    Turbo.morphElements(el, next);
    if (selected) el.setAttribute('aria-selected', selected);
}

// Заголовок группы строки таблицы — ближний `tr.table-group` выше неё.
function headOf(el) {
    let head = el.previousElementSibling;
    while (head && !head.matches('.table-group')) head = head.previousElementSibling;
    return head;
}

// Группа строки: ключ заголовка (`x-table.group` пишет `data-group`), у старых заголовков — их название без чисел; у
// плитки — пачка `[data-group]` вокруг неё. Без групп — пусто, и сравнивать нечего.
function groupOf(el) {
    if (!el) return null;
    if (el.matches('tr')) {
        const head = headOf(el);
        if (head) return head.dataset.group ?? head.querySelector('.table-group-name')?.textContent.replace(/\d+/g, '').trim() ?? '';
    }
    return el.parentElement?.closest('[data-group]')?.dataset.group ?? null;
}

// Строка таблицы ушла: число у заголовка её группы на одну меньше, пустая группа уходит вместе с заголовком.
function dropRow(el) {
    const head = el.matches('tr') ? headOf(el) : null;
    const next = el.nextElementSibling;
    el.remove();
    const count = head?.querySelector('[data-count]') ?? head?.querySelector('.nums');
    if (!count || !/^\d+$/.test(count.textContent.trim())) return;
    const left = Number(count.textContent) - 1;
    if (left > 0) count.textContent = String(left);
    else if (!next || next.matches('.table-group')) head.remove();
}

// Бейджи из `/live/badges` (`update` по `[data-badge=…]`): число в рядах шапки ПК катится, как у счётчика задач (`setBadge`).
document.addEventListener('turbo:before-stream-render', (e) => {
    const s = e.target;
    if (s.getAttribute('action') !== 'update' || !(s.getAttribute('targets') || '').startsWith('[data-badge=')) return;
    e.detail.render = (stream) => {
        const html = stream.templateElement.innerHTML;
        for (const el of stream.targetElements) setBadge(el, html);
    };
});

// Числа из ответа: пилюли вкладок (вспыхивает выросшая — StreamActions.count), бейджи и капсулы таб-бара. Итог в
// заголовке экрана ответ знает только суженным — уходящие строки вычитаются здесь.
function syncCounts(doc, gone) {
    const streams = [];
    for (const el of doc.querySelectorAll('[data-pill-count]')) {
        const key = el.dataset.pillCount, n = Number(el.textContent.replace(/\D/g, '')) || 0;
        const targets = `[data-pill-count="${CSS.escape(key)}"]`;
        if ([...document.querySelectorAll(targets)].some((own) => (Number(own.textContent.replace(/\D/g, '')) || 0) !== n)) {
            streams.push(`<turbo-stream action="count" count="${n}" targets='${targets}'></turbo-stream>`);
        }
    }
    if (streams.length) Turbo.renderStreamMessage(streams.join(''));
    // Все места с тем же ключом, а не первое: бейдж одного раздела стоит и в шапке телефона, и в шапке ПК (и в таб-баре).
    for (const el of doc.querySelectorAll('[data-total]')) {
        for (const own of document.querySelectorAll(`[data-total="${CSS.escape(el.dataset.total)}"]`)) {
            if (own.innerHTML !== el.innerHTML) own.innerHTML = el.innerHTML;
        }
    }
    for (const el of doc.querySelectorAll('[data-badge]')) {
        for (const own of document.querySelectorAll(`[data-badge="${CSS.escape(el.dataset.badge)}"]`)) setBadge(own, el.innerHTML);
    }
    if (gone) document.querySelectorAll('[data-shell-count]').forEach((el) => {
        const n = Number(el.textContent.replace(/\D/g, ''));
        if (n) el.textContent = String(Math.max(0, n - gone));
    });
}

// Счётчики — одним запросом на пачку событий (18.11.2026): каждое событие `badges` (сообщение, уведомление, шаг сделки)
// сразу тянуло `/live/badges`, а приходят они очередями. Первое ждёт 0,25–0,75 с (своя пауза у каждого окна), остальные
// за это время его не дублируют; пришло, пока запрос шёл, — ещё один после него. Скрытая вкладка спросит, когда покажется.
let badgesTimer = 0;
let badgesBusy = false;
let badgesAgain = false;
let badgesLate = false;
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && badgesLate) { badgesLate = false; badges(); } });

export function badges() {
    if (!topics.includes('user/')) return;
    badgesTimer ||= setTimeout(askBadges, 250 + Math.random() * 500);
}

async function askBadges() {
    badgesTimer = 0;
    if (document.visibilityState !== 'visible') { badgesLate = true; return; }
    if (badgesBusy) { badgesAgain = true; return; }
    badgesBusy = true;
    try {
        const r = await fetch('/live/badges', { headers: { Accept: 'text/vnd.turbo-stream.html' } });
        const date = Date.parse(r.headers.get('Date') || '');
        if (date) window.clockOffset = date - Date.now();
        if (r.ok) Turbo.renderStreamMessage(await r.text());
        document.dispatchEvent(new CustomEvent('badges:updated'));
    } catch {} finally {
        badgesBusy = false;
        if (badgesAgain) { badgesAgain = false; badges(); }
    }
}
