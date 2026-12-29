import * as Turbo from '@hotwired/turbo';
import { onResume, RESUME } from './lib/resume';
import { csrf } from './lib/http';
import { stopVisit } from './lib/visit-guard';

// Сеть и сессия без белых страниц.
// 419 (токен истёк: приложение лежало в фоне, вход в соседнем приложении сменил
// сессию) — форма не рисует «Страница устарела»: токен тихо обновляется со
// свежей страницы, и отправка повторяется сама. 429 — тост с временем ожидания.
// Обрыв связи — Turbo не перезагружает окно на /offline: тост «Нет связи» с
// «Повторить»; при возврате сети сам повторяется только переход — форму (её запрос мог
// дойти, потерялся лишь ответ) отправляет заново только человек. Ответа нет 50 с — тот же обрыв: сервер ждёт свободного
// воркера не дольше 15 с и работает не дольше 30 (`deploy/Caddyfile`, `octane.max_execution_time`) — раньше не режем то,
// что он ещё доделает.
// 500 на отправке формы — тост, форма и шторка с набранным на месте (не голая страница ошибки).
const TIMEOUT = 50_000;
// Первая попытка перехода или фрейма (GET) — 15 с, дальше тихий повтор с полным сроком (07.12.2026, Сергей на МегаФоне: нажатие
// не доходило до сервера, а тост «Нет связи» висел до конца 50 с). Страницы сервер отдаёт за 0,2–2 с.
const FIRST_TRY = 15_000;
// Обрывы копятся здесь и уходят следующим удачным запросом (`/client/failed` `kind=net`, журнал `net`, `net:failures`): маячок
// в момент обрыва по мёртвому соединению не дойдёт.
const NET_LOG = 'net:failures';
const retried = new Map();
let hiddenAt = null;
let away = 0;
let backAt = 0;
document.addEventListener('visibilitychange', () => {
    if (document.hidden) hiddenAt = Date.now();
    else if (hiddenAt) { away = Date.now() - hiddenAt; backAt = Date.now(); hiddenAt = null; }
});
function noteFailure(entry) {
    try {
        const list = JSON.parse(localStorage.getItem(NET_LOG) || '[]');
        list.push({
            ...entry, at: Date.now(), hidden: backAt && Date.now() - backAt < 120_000 ? away : 0,
            sw: !!navigator.serviceWorker?.controller, online: navigator.onLine !== false,
            app: !!(navigator.standalone || window.matchMedia?.('(display-mode: standalone)').matches),
        });
        localStorage.setItem(NET_LOG, JSON.stringify(list.slice(-30)));
    } catch {}
}
function sendFailures() {
    let list;
    try { list = JSON.parse(localStorage.getItem(NET_LOG) || '[]'); } catch { return; }
    if (!list.length || navigator.onLine === false) return;
    const left = list.filter((e) => !navigator.sendBeacon?.('/client/failed', new Blob([JSON.stringify({ _token: csrf(), kind: 'net', ...e })], { type: 'application/json' })));
    try { left.length ? localStorage.setItem(NET_LOG, JSON.stringify(left)) : localStorage.removeItem(NET_LOG); } catch {}
}

// «Не получилось» — словами по ответу и с причиной владельцу (04.11.2026: Сергей на парковке жал «Ответить», видел «Не
// получилось», а на сервере следов не было — 4xx не отчитываются). Beacon в `/client/failed` (`ClientFailureController`).
const FAILED = { 401: 'Нужен вход заново', 403: 'Нет доступа', 404: 'Не найдено', 419: 'Сессия обновилась, нужно повторить', 423: 'Устройство заблокировано' };
function failed(kind, url, status, frame = null, redirected = null) {
    const own = (u) => { try { const x = new URL(u, location.href); return x.pathname + x.search; } catch { return String(u ?? ''); } };
    navigator.sendBeacon?.('/client/failed', new Blob([JSON.stringify({
        _token: csrf(), kind, url: own(url).slice(0, 500), status: status || null, frame, redirected: redirected ? own(redirected).slice(0, 500) : null,
    })], { type: 'application/json' }));
    window.toast?.(FAILED[status] ?? 'Не получилось', 'danger');
}

export function netGuards() {
    const submitters = new WeakMap();
    document.addEventListener('turbo:submit-start', (e) => submitters.set(e.target, e.detail.formSubmission.submitter));

    // Своё ожидание у каждого запроса Turbo. Отмену Turbo глотает молча (WebKit и таймаут отдаёт как AbortError), поэтому
    // через 50 с проверяем сами: запрос ещё идёт (aria-busy у страницы, формы, фрейма) и он последний у своей цели —
    // отменяем и шлём turbo:fetch-request-error, как при обрыве: дальше ветка ниже и карточка строки (detail_controller).
    // Форма с выбранными файлами — без срока: фото по слабой сети честно грузятся дольше. Предзагрузку не трогаем.
    const latest = new WeakMap();
    const begun = new WeakMap();
    document.addEventListener('turbo:before-fetch-request', (event) => {
        const { fetchOptions, url } = event.detail;
        const target = event.target === document ? document.documentElement : event.target;
        begun.set(target, Date.now());
        if (!AbortSignal.any || !fetchOptions.signal) return;
        if (fetchOptions.body instanceof FormData && [...fetchOptions.body.values()].some((v) => v instanceof File && v.size)) return;
        const get = (fetchOptions.method || 'GET').toUpperCase() === 'GET';
        const token = {};
        const stop = new AbortController();
        latest.set(target, token);
        fetchOptions.signal = AbortSignal.any([fetchOptions.signal, stop.signal]);
        setTimeout(() => {
            if (latest.get(target) !== token || !target.hasAttribute?.('aria-busy')) return;
            stop.abort();
            target.dispatchEvent(new CustomEvent('turbo:fetch-request-error', {
                bubbles: true, cancelable: true, detail: { request: { url }, error: new DOMException('Нет ответа', 'TimeoutError') },
            }));
        }, get && !retried.has(String(url?.href ?? url)) ? FIRST_TRY : TIMEOUT);
    });
    // Фрейм или страница загрузились, либо из фрейма уже отправляют форму, — срок прежней загрузки снят. Занятость (aria-busy) у
    // фрейма общая с отправкой его формы: без этого через 15 с после открытия окна выдачи отправка принималась за обрыв, и окно
    // перезагружалось посреди неё (22.12.2026, Сергей на парковке, четыре раза за пять минут).
    const settled = (target) => { if (target) latest.delete(target); };
    document.addEventListener('turbo:frame-load', (event) => settled(event.target));
    document.addEventListener('turbo:load', () => settled(document.documentElement));
    document.addEventListener('turbo:submit-start', (event) => settled(event.target.closest?.('turbo-frame')));

    document.addEventListener('turbo:before-fetch-response', async (event) => {
        const { fetchResponse } = event.detail;
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        if (fetchResponse.statusCode === 419 && form && !form.dataset.retried) {
            event.preventDefault();
            form.dataset.retried = '1';
            if (await refreshCsrf()) form.requestSubmit(submitters.get(form) ?? undefined);
            else window.toast?.('Сессия обновилась, нужно отправить ещё раз', 'danger');
            setTimeout(() => delete form.dataset.retried, 5000);
            return;
        }
        if (form && fetchResponse.statusCode >= 500) {
            event.preventDefault();
            failed('form', form.action, fetchResponse.statusCode);
            return;
        }
        // Переход, на который ответил не Laravel, а Caddy: 504 — свободного воркера не дождались (`max_wait_time`), 502 —
        // приложение перезапускается. Тела у такого ответа нет, Turbo нарисовал бы пустой экран — остаёмся на месте.
        if (!form && [502, 504].includes(fetchResponse.statusCode)) {
            event.preventDefault();
            stopVisit();
            const url = fetchResponse.response?.url || fetchResponse.location?.href;
            window.toast?.('Сервер занят', { kind: 'danger', action: url ? { label: 'Повторить', run: () => Turbo.visit(url) } : undefined });
            return;
        }
        if (fetchResponse.statusCode === 429) {
            event.preventDefault();
            if (!form) stopVisit();
            document.dispatchEvent(new Event('press:clear'));
            const wait = Number(fetchResponse.header('Retry-After') || 0);
            window.toast?.(wait ? `Слишком много попыток, через ${wait} с` : 'Слишком много попыток', 'danger');
        }
    });

    let retry = null;
    document.addEventListener('turbo:fetch-request-error', (event) => {
        event.preventDefault();
        const { request } = event.detail;
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        const href = String(request?.url?.href ?? request?.url ?? '');
        const target = event.target === document ? document.documentElement : event.target;
        const frame = event.target?.matches?.('turbo-frame') ? event.target : null;
        noteFailure({
            url: (() => { try { const u = new URL(href, location.href); return (u.host !== location.host ? u.host : '') + u.pathname + u.search; } catch { return href; } })().slice(0, 500),
            waited: begun.has(target) ? Date.now() - begun.get(target) : null, attempt: retried.has(href) ? 2 : 1,
            error: String(event.detail.error?.name || event.detail.error?.message || '').slice(0, 40), frame: form ? 'form' : (frame?.id || null),
        });
        // Переход или фрейм (не форма, не карточка строки — у неё своё «Повторить») — один тихий повтор: обрыв на мобильной сети
        // часто одиночный, а тост с «Повторить» человек видел на каждом втором нажатии.
        if (!form && href && !retried.has(href) && !frame?.matches('#detail')) {
            retried.set(href, Date.now());
            setTimeout(() => retried.delete(href), 120_000);
            if (frame) frame.reload?.();
            else Turbo.visit(href, { action: 'replace' });
            return;
        }
        if (!form) stopVisit();
        // Карточка строки сама пишет «Нет связи» с «Повторить» на месте заготовки (detail_controller#failed); повтор
        // визитом открыл бы весь список заново.
        if (!form && event.target?.matches?.('turbo-frame#detail')) return;
        // Мелкие действия (закладка, прочитано) — в очередь: уйдут сами, когда появится сеть.
        if (form?.hasAttribute('data-queue')) { enqueue(form); window.toast?.('Нет связи, отправим, когда появится'); return; }
        const again = form ? () => form.requestSubmit(submitters.get(form) ?? undefined) : () => Turbo.visit(request.url.href);
        retry = form ? null : again;
        window.toast?.('Нет связи', { kind: 'danger', action: { label: 'Повторить', run: again } });
    });
    window.addEventListener('online', () => { document.documentElement.removeAttribute('data-net'); const r = retry; retry = null; r?.(); flush(); });
    document.addEventListener('turbo:load', () => { if (navigator.onLine !== false) { flush(); sendFailures(); } });
    sendFailures();
    window.addEventListener('offline', () => document.documentElement.setAttribute('data-net', 'offline'));
    if (navigator.onLine === false) document.documentElement.setAttribute('data-net', 'offline');

    // Фрейм пришёл без фрейма: редирект на вход — идём на вход целиком, иначе тост.
    document.addEventListener('turbo:frame-missing', (event) => {
        event.preventDefault();
        const { response } = event.detail;
        if (response.redirected && /\/login/.test(response.url)) { Turbo.visit('/login'); return; }
        const frame = event.target;
        failed('frame', frame.getAttribute?.('src') || response.url, response.status, frame.id || null, response.redirected ? response.url : null);
    });

    // Обрыв уходит в консоль как rejection — страница в порядке, тост уже показан.
    window.addEventListener('unhandledrejection', (event) => {
        if (event.reason instanceof TypeError && /load failed|failed to fetch|networkerror/i.test(event.reason.message)) event.preventDefault();
    });

    // Вернулись из фона после долгой паузы — обновить токен до того, как нажмут «Сохранить». Страница сама обновилась
    // при возврате (core/fresh.js freshness, идёт раньше) — токен придёт с ней, второй запрос не нужен.
    onResume((away) => { if (away > 20 * 60 * 1000 && Date.now() - (window.xcarRefreshedAt || 0) > 5000) refreshCsrf(); }, RESUME.token);
}

// Свежий токен со своей же страницы: meta и все _token в формах.
export async function refreshCsrf() {
    try {
        const html = await (await fetch(location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' })).text();
        const token = new DOMParser().parseFromString(html, 'text/html').querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return null;
        document.querySelector('meta[name="csrf-token"]').content = token;
        document.querySelectorAll('input[name="_token"]').forEach((i) => { i.value = token; });
        return token;
    } catch {
        return null;
    }
}

// Очередь действий без сети: форма с data-queue (закладка, прочитано) запоминается
// в localStorage и отправляется при возврате сети или на следующей загрузке; ответ-стрим
// применяется, если строка ещё на экране. Ответ сервера (любой) — выбросить, обрыв — оставить.
// Очередь своя у каждого пользователя: вошёл другой на том же телефоне — чужое от его имени не уходит.
const queueKey = () => `net:queue:${document.querySelector('meta[name="user-id"]')?.content ?? ''}`;
function enqueue(form) {
    const QUEUE = queueKey();
    const body = [...new FormData(form)].filter(([k, v]) => k !== '_token' && !(v instanceof File));
    try {
        const list = JSON.parse(localStorage.getItem(QUEUE) || '[]');
        list.push({ url: new URL(form.action, location.href).href, method: (form.method || 'post').toUpperCase(), body, at: Date.now() });
        localStorage.setItem(QUEUE, JSON.stringify(list.slice(-50)));
    } catch {}
}

let flushing = false;
export async function flush() {
    if (flushing) return;
    const QUEUE = queueKey();
    let list;
    try { list = JSON.parse(localStorage.getItem(QUEUE) || '[]'); } catch { return; }
    if (!list.length) return;
    flushing = true;
    const keep = [];
    let sent = 0;
    for (const item of list) {
        if (Date.now() - item.at > 24 * 3600 * 1000) continue;
        const body = new FormData();
        body.append('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
        item.body.forEach(([k, v]) => body.append(k, v));
        try {
            const r = await fetch(item.url, { method: item.method, body, credentials: 'same-origin', headers: { Accept: 'text/vnd.turbo-stream.html, text/html' } });
            if (r.status === 419) { await refreshCsrf(); keep.push(item); continue; }
            if (!r.ok) continue;
            sent++;
            if ((r.headers.get('Content-Type') || '').includes('turbo-stream')) Turbo.renderStreamMessage(await r.text());
        } catch {
            keep.push(item);
        }
    }
    try { localStorage.setItem(QUEUE, JSON.stringify(keep)); } catch {}
    flushing = false;
    if (sent) window.toast?.('Отправлено');
}
