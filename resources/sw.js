// Service worker XCAR. Отдаётся через /sw.js (PwaController::worker): VERSION
// подставляется из хэша сборки, так что после каждой выкладки кэш свежий сам.
// HTML — только из сети (страницы живые), при обрыве — /offline; запрос HTML
// уходит параллельно старту воркера (navigation preload). Сборка, шрифт и
// картинки — из кэша. Картинки — только сжатые версии (/hot/: w320…w960, ~30–80 КБ), до 300 штук
// (~15 МБ): у iOS потолок около 50. Оригиналы (/media/, ~200–400 КБ) не храним — их открывают редко
// (увеличение, «Скачать»), хватает HTTP-кэша браузера. При установке качаем только сам app.js, app.css,
// шрифт и /offline: сканер QR (1 МБ), редактор и прочие куски лягут в кэш при первом использовании.
// Кэш — только ускорение: не записался (место кончилось) — ответ всё равно из
// сети, а кэш картинок сбрасывается. Раньше отказ записи ронял сам ответ: у
// телефона с полным хранилищем не грузились стили и новые фото.
const VERSION = '__VERSION__';
// Принудительный сброс у всех (07.10.2026, владелец: «приложение бесконечно обновляется — сделай форс апдейт»; ещё раз
// 08.10.2026 и 11.10.2026: у начальника не видно изменений; 17.11.2026 — у Романа старая версия): сменили метку (`PwaController::RESET`) — новая версия воркера
// стирает все кэши — сборку, экраны и картинки, и открытые окна перезагружаются один раз; сервер разово шлёт
// `Clear-Site-Data: "cache"` (`ResolveSurface`) — браузер выбрасывает и свой HTTP-кэш.
const RESET = '__RESET__';
const STATIC = `static-${VERSION}-${RESET}`;
// Картинки — без версии сборки: адреса /hot/ от выкладки не меняются. С версией каждая выкладка стирала у всех до 300
// миниатюр, и при 6–7 выкладках в час списки с фото грузились заново каждые 10–20 минут (19.10.2026).
const MEDIA = `media-${RESET}`;
const PAGES = `pages-${VERSION}-${RESET}`;
const MEDIA_LIMIT = 300;
const PAGES_LIMIT = 30;
// Экраны, которые нельзя показывать из кэша: вход, выход, служебное.
// Корень сайта — лендинг гостя: вошедшему он редирект в список, из кэша его показывать нельзя. У CRM и XCAR Tasks корень —
// экран задач и точка запуска с иконки (`Surface::home`): он из кэша (16.12.2026, Андрей и Владислав в машине на плохой
// мобильной связи: CRM с иконки висела на заставке, пока сеть не ответит, — копии корня не было никогда, а у сайта была).
// Страница оплаты `/pay/{code}` — тоже (02.12.2026: из копии возвращалась стёртая почта, а «Оплачено» могло показаться старым).
const ROOT_SCREEN = '__ROOT_SCREEN__' === '1';
const NO_PAGE_CACHE = ROOT_SCREEN
    ? /^\/(login|logout|register|password|passkey|i|offline|dev|live|up|pay)(\/|$)/
    : /^\/($|(login|logout|register|password|passkey|i|offline|dev|live|up|pay)(\/|$))/;
// Предложения CRM до 04.11.2026 жили на корне и из кэша не показывались — на `/offers` так и остаётся; на сайте `/offers` —
// каталог, он кэшируется как прежде.
const NO_LIST_CACHE = self.location.hostname === '__CRM_HOST__' ? /^\/offers$/ : null;

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        // Обновление после выкладки, а не первая установка: файлы сборки — не в ту же секунду, что запуск (`turn`).
        if (self.registration.active) await pause(5000);
        const cache = await caches.open(STATIC);
        let assets = [];
        try {
            const manifest = await (await fetch('/build/manifest.json', { cache: 'no-cache' })).json();
            // Точки входа (app.js, app.css) и их css — не каждый кусок сборки. И редактор письма с Trix (04.12.2026: после выкладки
            // кусок редактора пришёл через 16 с после «Ответить», поле письма всё это время было пустой полосой).
            const editor = /controllers\/editor_controller\.js$|\/trix\/|lib\/trix\.js$/;
            assets = Object.entries(manifest).filter(([src, e]) => e.isEntry || editor.test(src)).flatMap(([, e]) => [e.file, ...(e.css || [])]).map((f) => '/build/' + f);
        } catch {}
        const precache = () => cache.addAll(['/offline', '/fonts/sf-pro.woff2', ...assets]);
        // Места нет — освобождаем картинки и экраны прошлых версий и пробуем ещё раз; не вышло — ставимся без
        // запаса: иначе остался бы старый воркер, у которого и ломается загрузка.
        try { await precache(); } catch {
            await dropHeavy();
            try { await precache(); } catch {}
        }
        await self.skipWaiting();
    })());
});

// Новая версия после выкладки (был кэш прошлой сборки) — открытые окна обновляются сами (04.10.2026, владелец: «у них
// всё тот же ярлык»): ярлык на iPhone живёт в памяти днями, а старый код страницы ждал бы полного перехода. Когда — решает
// окно (pwa_controller): сразу, если человек ничего не делает, иначе следующим переходом (16.10.2026: navigate() у всех
// окон перезагружал страницу под пальцем — с открытой шторкой и набранным).
self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        const update = keys.some((k) => (k.startsWith('static-') && k !== STATIC) || (k.startsWith('pages-') && k !== PAGES));
        await Promise.all(keys.filter((k) => ![STATIC, MEDIA, PAGES].includes(k)).map((k) => caches.delete(k)));
        await self.registration.navigationPreload?.enable();
        await self.clients.claim();
        if (!update) return;
        for (const client of await self.clients.matchAll({ type: 'window' })) client.postMessage({ reload: true });
    })());
});

// Одно соединение на запуске (22.12.2026, `notes/vpn-dostup-2026-12-01.md`). Приложение с иконки рисует экран из кэша, и всё
// остальное — страница, фото, бейджи, поток — уходило разом, пока соединения ещё нет: iPhone открывал 3–4 сразу, и у МегаФона,
// Билайна и Ловителя следующие замораживало минуты на две. Теперь первым идёт один запрос, остальные ждут его ответа, но не
// дольше 4 с: дальше они едут по уже открытому соединению HTTP/2. Ответ был недавно — очереди нет вовсе.
const FRESH = 60_000, HOLD = 4000;
let answeredAt = 0;
let leader = null;
const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const connected = () => Date.now() - answeredAt < FRESH;
const isStatic = (path) => /^\/(media|hot|build|fonts|pwa|images|clean)\/|^\/icons\.svg$/.test(path);

// `proves` — говорит ли ответ о соединении: файл мог прийти с диска браузера (быстрее 40 мс), тогда ведущим идёт следующий.
function lead(promise, proves = () => true) {
    const mine = promise.then(() => { if (proves()) answeredAt = Date.now(); }, () => {}).finally(() => { if (leader === mine) leader = null; });
    leader = mine;
    return promise;
}

async function turn() {
    const until = Date.now() + HOLD;
    while (!connected() && leader && Date.now() < until) await Promise.race([leader, pause(until - Date.now())]);
}

// Файл (фото, сборка) тоже бывает ведущим (22.12.2026, вечер, Ловител: приложение вернулось из фона, фото в очередь не вставало, и
// вместе с потоком и маяком это были три соединения за секунду — следующие заморозило).
async function net(request) {
    await turn();
    if (connected() || leader) return fetch(request);
    const started = Date.now();
    return lead(fetch(request), isStatic(new URL(request.url).pathname) ? () => Date.now() - started > 40 : undefined);
}

// Соединение для того, что воркер сам не ведёт, — потока событий и маяков: нет ни ответа, ни ведущего — открываем коротким `/up`.
async function open() {
    await turn();
    if (!connected() && !leader) lead(fetch('/up', { cache: 'no-store' })).catch(() => {});
    await turn();
}

// Свежие ответы на запуск с иконки — по адресу, несколько секунд (см. fetch ниже).
const recent = new Map();

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== location.origin) return;

    if (url.pathname === '/icons.svg' || url.pathname.startsWith('/build/') || url.pathname.startsWith('/fonts/') || url.pathname.startsWith('/pwa/') || url.pathname.startsWith('/images/')) {
        event.respondWith(cacheFirst(event, STATIC, request).then((response) => {
            if (response.status === 404 && url.pathname.startsWith('/build/assets/')) later(event, deadBuild(event.clientId));
            return response;
        }));
        return;
    }
    if (url.pathname.startsWith('/hot/')) {
        event.respondWith(cacheFirst(event, MEDIA, request, MEDIA_LIMIT));
        return;
    }
    // Экран показан из кэша, свежий уже пришёл следом — тихий replace страницы (app.js stalePage) получает его, а не
    // рисует ту же страницу на сервере второй раз.
    const fresh = request.mode !== 'navigate' && !request.headers.get('Turbo-Frame') && (request.headers.get('Accept') || '').includes('text/html') && recent.get(url.href);
    if (fresh && Date.now() - fresh.at < 10_000) {
        recent.delete(url.href);
        event.respondWith(fresh.response);
        return;
    }
    // Запуск с иконки: последний экран из кэша сразу, свежий — следом (страница сама
    // перечитывает себя морфом, если старше 5 с — app.js, meta rendered-at).
    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            const cacheable = !NO_PAGE_CACHE.test(url.pathname) && !NO_LIST_CACHE?.test(url.pathname);
            const network = lead((async () => {
                const response = (await event.preloadResponse) || (await fetch(request));
                if (response.redirected && /\/login(\/|$|\?)/.test(new URL(response.url).pathname)) later(event, caches.delete(PAGES));
                // `no-store` — экраны менеджера под замком (DeviceGate): с ценами в кэш воркера не ложатся.
                // Перенаправленный ответ — не копия этого адреса (`/?preset=…` → `/offers`): в кэш не кладём.
                else if (cacheable && response.ok && !response.redirected && (response.headers.get('Content-Type') || '').includes('text/html') && !/no-store/.test(response.headers.get('Cache-Control') || '')) {
                    // Страница отдаётся браузеру сразу, запись в кэш — следом: иначе <head> со стилями ждал бы диска.
                    // Не записалось — страница всё равно показана из сети, а не «нет связи».
                    later(event, store(PAGES, request, response.clone(), PAGES_LIMIT));
                }
                return response;
            })());
            const cached = cacheable && await (await caches.open(PAGES)).match(request);
            // Экран менеджера, которого касается замок (X-Lockable, DeviceGate): сначала сеть, кэш — только если она не
            // успела за 0,7 с. Включили замок — сервер отвечает окном подтверждения, и экран с ценами из кэша не мелькает.
            if (cached && cached.headers.get('X-Lockable')) {
                const quick = await Promise.race([network.catch(() => null), new Promise((r) => setTimeout(r, 700))]);
                if (quick) return quick;
            }
            if (cached) {
                later(event, network.then(async (response) => {
                    // Страницы больше нет у этого человека (предложение ушло от него) — копия с ценами из кэша уходит.
                    if (response.status === 404 || response.status === 403) {
                        try { await (await caches.open(PAGES)).delete(request); } catch {}
                        return;
                    }
                    if (!response.ok || response.redirected) return;
                    // В сети уже другая сборка (выкладка, а этот воркер ещё прежний): экран из кэша — со старыми файлами,
                    // и тихое обновление страницы (app.js stalePage) приведёт Turbo к полной перезагрузке. Старую копию
                    // выбрасываем раньше, чем страница перезагрузится: иначе, если свежая не легла в кэш (место на
                    // iPhone), каждая перезагрузка снова получала старую — петля (10.10.2026, «pwa: петля перезагрузок»).
                    const build = response.headers.get('X-Build');
                    if (build && cached.headers.get('X-Build') !== build) {
                        try {
                            const pages = await caches.open(PAGES);
                            const current = await pages.match(request);
                            if (current && current.headers.get('X-Build') !== build) await pages.delete(request);
                        } catch {}
                    }
                    for (const [key, entry] of recent) if (Date.now() - entry.at > 10_000) recent.delete(key);
                    recent.set(url.href, { response: response.clone(), at: Date.now() });
                }).catch(() => {}));
                return cached;
            }
            // Копии нет, а сервер молчит 8 с — экран «Сервер не отвечает» вместо заставки (18.12.2026, Иван Орлов на МТС: наш
            // ответ TLS терялся по дороге, приложение висело на заставке минутами). Запрос не отменяем: придёт — ляжет в кэш,
            // а экран сам опрашивает `/up` и перезагружается. 8 с — чтобы на просто медленной сети не пугать зря.
            const slow = new Promise((r) => setTimeout(() => r(SLOW), 8000));
            try {
                const first = await Promise.race([network, slow]);
                if (first !== SLOW) return first;
                // Ответил позже — экран «Сервер не отвечает» открывает страницу сразу, а не ждёт своей следующей попытки.
                later(event, network.then(async () => {
                    const client = event.resultingClientId && await self.clients.get(event.resultingClientId);
                    client?.postMessage({ answered: true });
                }).catch(() => {}));
                return (await waiting()) || await network;
            } catch { return caches.match('/offline'); }
        })());
        return;
    }
    // Остальное — мимо воркера, как и было; пока соединения нет — в очередь. Поток событий и куски видео не трогаем: воркер
    // iOS засыпает и обрывает длинный ответ.
    if (connected() || request.headers.has('Range') || (request.headers.get('Accept') || '').includes('text/event-stream')) return;
    event.respondWith(net(request));
});

const SLOW = Symbol('slow');

// Экран `/offline` из кэша с пометкой «сервер молчит» (`data-why="slow"`); нет его в кэше — `null`, ждём сеть дальше.
async function waiting() {
    try {
        const page = await caches.match('/offline');
        if (!page) return null;
        const html = (await page.text()).replace('data-why="offline"', 'data-why="slow"');
        return new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    } catch { return null; }
}

// Файла сборки нет на сервере (404) — окно показано экраном прошлой сборки, а её файлы выкладка уже стёрла (14.12.2026, Катя:
// XCAR Chat с iPhone три минуты стоял без стилей и скриптов; кэш сборки у воркера iOS выбросил, а app.js, который сам
// перезагружает устаревший экран, — тот самый пропавший файл). Экраны из кэша — прочь, воркер — проверить обновление, окно —
// заново из сети; одно окно не чаще раза в 30 с, чтобы выкладка посреди загрузки не дала петлю.
const healed = new Map();
async function deadBuild(clientId) {
    try { await caches.delete(PAGES); } catch {}
    try { await self.registration.update(); } catch {}
    const client = clientId && await self.clients.get(clientId);
    if (!client || client.type !== 'window' || Date.now() - (healed.get(client.url) || 0) < 30_000) return;
    healed.set(client.url, Date.now());
    try { await client.navigate(client.url); } catch {}
}

// Дописать в фоне, продлив жизнь воркера. Позднее продление старые WebKit отбивают (InvalidStateError) — тогда просто
// в фоне: ответ странице от этого пострадать не должен.
function later(event, promise) {
    try { event.waitUntil(promise); } catch { promise.catch(() => {}); }
}

async function cacheFirst(event, name, request, limit) {
    try {
        const hit = await (await caches.open(name)).match(request);
        if (hit) return hit;
    } catch {}
    const response = await net(request);
    // Картинка уходит странице сразу (рисуется по мере загрузки), запись в кэш — следом, не задерживая её.
    if (response.ok) later(event, store(name, request, response.clone(), limit));
    return response;
}

// Запись в кэш с обрезкой по лимиту. Обрезка перебирает все ключи — на каждой картинке это дорого, поэтому в среднем
// раз в 20 записей; случайно, а не счётчиком: iOS часто перезапускает воркер, и счётчик до 20 не доходил бы.
async function store(name, request, response, limit) {
    try {
        const cache = await caches.open(name);
        await cache.put(request, response);
        if (limit && Math.random() < 0.05) await trim(cache, limit);
    } catch {
        await dropHeavy();
    }
}

// Картинки и экраны всех версий — то, что можно выбросить, когда хранилище полно.
async function dropHeavy() {
    try {
        const keys = await caches.keys();
        await Promise.all(keys.filter((k) => k.startsWith('media-') || k.startsWith('pages-')).map((k) => caches.delete(k)));
    } catch {}
}

async function trim(cache, limit) {
    const keys = await cache.keys();
    if (keys.length > limit) await Promise.all(keys.slice(0, keys.length - limit).map((k) => cache.delete(k)));
}

// Пуш. Основной формат — Declarative Web Push (iOS 18.4+ показывает без
// воркера); здесь тот же JSON разбирается для Android.
// Поверхность по хосту service worker: иконка уведомления — своя у каждого приложения.
const surface = () => ['crm', 'park'].find((name) => location.hostname.startsWith(`${name}.`)) ?? 'site';

// Страница просит забыть экраны: выход.
self.addEventListener('message', (event) => {
    if (event.data?.forgetPages) later(event, caches.delete(PAGES));
    // Приложение вернулось из фона — соединение, скорее всего, закрыто (`lib/resume.js`).
    if (event.data?.cold) answeredAt = 0;
    // Страница ждёт первого ответа сервера, чтобы открыть поток (`lib/calm.js`).
    if (event.data?.connected) later(event, open().then(() => event.ports[0]?.postMessage(true)));
});

// Подписку сменили без нас (истекла, ключи обновились) — подписаться заново теми же настройками; на сервер новую
// отнесёт страница при запуске (push-sync.js): у service worker нет токена формы.
self.addEventListener('pushsubscriptionchange', (event) => {
    const options = event.oldSubscription?.options;
    if (options) event.waitUntil(self.registration.pushManager.subscribe(options).catch(() => {}));
});

self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data?.json() ?? {}; } catch { data = { notification: { title: event.data?.text() || 'XCAR' } }; }
    const n = data.notification || data;
    if (n.app_badge !== undefined && navigator.setAppBadge) navigator.setAppBadge(n.app_badge);
    event.waitUntil(self.registration.showNotification(n.title || 'XCAR', {
        body: n.body || '',
        icon: `/pwa/${surface()}/icon-192.png`,
        badge: `/pwa/${surface()}/icon-mono-512.png`, // Android рисует бейдж силуэтом
        tag: n.tag,
        // Важное висит, пока его не нажмут или не смахнут (Chrome на ПК); новое с тем же tag снова звенит.
        requireInteraction: !!data.important,
        renotify: !!(data.important && n.tag),
        data: { navigate: n.navigate || '/' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.navigate || '/', location.origin).href;
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
        const open = list.find((c) => 'focus' in c);
        // Открытое окно переходит само (Turbo.visit в pwa_controller) — без перезагрузки и без разрыва live.
        if (open) { open.postMessage({ navigate: target }); return open.focus(); }
        return self.clients.openWindow(target);
    }));
});
