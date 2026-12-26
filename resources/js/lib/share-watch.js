import { onHide, onResume } from './resume';
import { beacon } from './calm';
import { csrf } from './http';

// Зависшая заставка Android после «Поделиться» (26.12.2026). 24 и 25.12 у Армена (Chrome 159, приложение с экрана «Домой»)
// после листа «Поделиться» приложение открывалось белым экраном с логотипом: страница под ним жива и ходит на сервер, а
// нажатий нет, помог только запуск с нуля. С сервера не видно, рисует ли страница кадры и доходят ли касания, — записываем
// на телефоне: что было при каждом открытии после «Поделиться», и если дальше приложение запустили заново, шлём это
// (`/client/failed` `kind=share-frozen`, журнал `share`). Перешёл куда-то сам — всё в порядке, запись стёрта. Человек
// ничего не видит.
const KEY = 'share:watch';
const KEEP = 30 * 60_000;
const LOOK = 20_000;

let rec = null;
let look = null;
let tapAt = 0;

const installed = () => window.matchMedia?.('(display-mode: standalone)').matches;
const read = () => { try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch { return null; } };
const save = () => { try { localStorage.setItem(KEY, JSON.stringify(rec)); } catch {} };
const forget = () => { stop(); rec = null; try { localStorage.removeItem(KEY); } catch {} };

export function shareWatch() {
    if (!/Android/.test(navigator.userAgent) || !navigator.share || window.top !== window || !installed()) return;
    report();

    // Одна дверь на все «Поделиться»: лист зовётся тем же вызовом в том же нажатии, ответ — прежний промис.
    const native = navigator.share.bind(navigator);
    navigator.share = (data) => {
        const files = data?.files ?? [];
        stop();
        const mine = rec = { at: Date.now(), path: location.pathname.slice(0, 100), files: files.length, bytes: files.reduce((s, f) => s + f.size, 0), sheet: 'open', opens: [] };
        save();
        const done = (how) => { if (rec === mine) { mine.sheet = `${how} ${Math.round((Date.now() - mine.at) / 1000)}`; save(); } };
        const result = native(data);
        result.then(() => done('ok'), (e) => done(String(e?.name || 'error').slice(0, 30)));
        return result;
    };

    onHide(stop);
    onResume(watch, 1);
    document.addEventListener('pointerdown', () => { tapAt = Date.now(); if (look) look.open.taps++; }, { capture: true, passive: true });
    // Переход сразу за касанием — человек пользуется приложением; живые обновления переходят и сами.
    const used = () => { if (rec && Date.now() - tapAt < 5000) forget(); };
    document.addEventListener('turbo:visit', used);
    document.addEventListener('turbo:submit-start', used);
}

// Открыли после «Поделиться»: первые 20 с считаем кадры, касания и самую долгую остановку страницы.
function watch() {
    if (!rec) return;
    if (Date.now() - rec.at > KEEP) { forget(); return; }
    stop();
    const began = performance.now();
    const open = { after: Math.round((Date.now() - rec.at) / 1000), ms: 0, frames: 0, gap: 0, taps: 0, focus: false, w: innerWidth, h: innerHeight };
    rec.opens = [...rec.opens, open].slice(-8);
    let last = began;
    const frame = () => { open.frames++; look.raf = requestAnimationFrame(frame); };
    const tick = () => {
        const now = performance.now();
        open.gap = Math.max(open.gap, Math.round(now - last));
        last = now;
        open.ms = Math.round(now - began);
        open.focus = document.hasFocus();
        save();
        if (open.ms > LOOK) stop();
    };
    look = { open, tick, timer: setInterval(tick, 1000), raf: 0 };
    look.raf = requestAnimationFrame(frame);
}

function stop() {
    if (!look) return;
    const { timer, raf, open } = look;
    clearInterval(timer);
    cancelAnimationFrame(raf);
    look = null;
    if (rec?.opens.includes(open)) save();
}

// Запуск с нуля: прежняя запись цела — после «Поделиться» приложение открывали, но никуда в нём не перешли.
function report() {
    const was = read();
    try { localStorage.removeItem(KEY); } catch {}
    if (!was?.opens?.length) return;
    const back = Math.round((Date.now() - was.at) / 1000);
    if (back * 1000 - was.opens.at(-1).after * 1000 > KEEP) return;
    const how = performance.getEntriesByType?.('navigation')[0]?.type;
    beacon('/client/failed', { _token: csrf(), kind: 'share-frozen', ...was, restart: back, how });
}
