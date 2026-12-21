import { csrf } from './http';

// Замер связи (22.12.2026). У офиса на МегаФоне, у Сергея дома (Ловител) и на мобильном МегаФоне до нашего сервера
// доходит только первый пакет приветствия TLS, второй режут по дороге. Какой вход через Яндекс пройдёт у них, заранее не
// знает никто (ВМ облака под белыми списками открылась на 4 модемах из 35, общие адреса Яндекса — на 34), поэтому меряем
// на тех самых телефонах. Раз в полчаса, в простое, у вошедших: каждый путь из `<meta name="net-probes">` открывается новым
// подключением (своё имя и случайный параметр), итог — по одному на путь, уходит следующим удачным запросом. Человек
// ничего не видит и не ждёт. Сводка по операторам — `deploy/tcp-watch.py --probes`.
const EVERY = 30 * 60 * 1000;
const WAIT = 10_000;
const AT = 'net:probe-at';
const OUT = 'net:probes';

function targets() {
    if (!document.querySelector('meta[name="user-id"]')?.content) return null;
    try { return JSON.parse(document.querySelector('meta[name="net-probes"]')?.content || 'null'); } catch { return null; }
}

function pending() {
    try { return JSON.parse(localStorage.getItem(OUT) || '[]'); } catch { return []; }
}

function send() {
    const list = pending();
    if (!list.length || navigator.onLine === false || !navigator.sendBeacon) return;
    const left = list.filter((run) => !navigator.sendBeacon('/client/failed',
        new Blob([JSON.stringify({ _token: csrf(), kind: 'probe', ...run })], { type: 'application/json' })));
    try { left.length ? localStorage.setItem(OUT, JSON.stringify(left)) : localStorage.removeItem(OUT); } catch {}
}

async function one(path, url) {
    const started = performance.now();
    try {
        await fetch(`${url}${url.includes('?') ? '&' : '?'}r=${Math.random().toString(36).slice(2)}`,
            { mode: 'no-cors', cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(WAIT) });
        return { path, ok: true, ms: Math.round(performance.now() - started) };
    } catch (error) {
        return { path, ok: false, ms: Math.round(performance.now() - started), error: String(error?.name || '').slice(0, 40) };
    }
}

async function run() {
    const list = targets();
    if (!list || document.hidden || navigator.onLine === false || !AbortSignal.timeout) return;
    try {
        if (Date.now() - Number(localStorage.getItem(AT) || 0) < EVERY) return;
        localStorage.setItem(AT, String(Date.now()));
    } catch { return; }
    const results = await Promise.all(Object.entries(list).map(([path, url]) => one(path, url)));
    // Ушли в фон посреди замера — таймеры iOS стояли, «не дождались» ничего не значит.
    if (document.hidden) return;
    const app = !!(navigator.standalone || window.matchMedia?.('(display-mode: standalone)').matches);
    const conn = String(navigator.connection?.type || navigator.connection?.effectiveType || '').slice(0, 10) || null;
    try { localStorage.setItem(OUT, JSON.stringify([...pending(), { at: Date.now(), app, conn, results }].slice(-20))); } catch {}
    send();
}

export function netProbe() {
    const later = () => (window.requestIdleCallback ? requestIdleCallback(() => run(), { timeout: 15_000 }) : setTimeout(run, 2000));
    document.addEventListener('turbo:load', () => { send(); setTimeout(later, 8000); });
}
