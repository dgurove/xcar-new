// Спокойные повторы и одно соединение на запуске (22.12.2026, notes/vpn-dostup-2026-12-01.md). Журналы прода: iPhone на
// МегаФоне, Билайне и Ловителе, открывший в одну секунду 3–4 соединения, следующим новым ответа уже не получает, и частые
// повторы эту заморозку (около двух минут) продлевают. Поэтому: на запуске остальные ждут первого ответа (`whenConnected`,
// очередь держит воркер — `turn` в `sw.js`), а молчащий сервер не спрашиваем каждые две секунды (`pauseAfter`).
export const SILENT = 8000;

// Сколько ждать до следующей попытки. Отказали сразу (выкладка, нет сети) — скоро; молчит до срока — 20 с, дальше чуть
// больше двух минут: столько длится заморозка, и стучаться в неё нельзя.
export function pauseAfter(silent, tries) {
    if (silent) return tries > 1 ? 125_000 : 20_000;
    return Math.min(30_000, 1000 * 2 ** Math.max(0, tries - 1));
}

// Запрос со сроком: ответ, null и «молчал ли сервер».
export async function ask(url, init = {}, wait = SILENT) {
    const stop = new AbortController();
    let silent = false;
    const timer = setTimeout(() => { silent = true; stop.abort(); }, wait);
    try {
        return { response: await fetch(url, { ...init, signal: stop.signal }), silent: false };
    } catch {
        return { response: null, silent };
    } finally {
        clearTimeout(timer);
    }
}

// Соединение с сервером уже есть. Воркера нет — страница только что пришла из сети, ждать нечего.
export function whenConnected() {
    const worker = navigator.serviceWorker?.controller;
    if (!worker) return Promise.resolve();
    return new Promise((resolve) => {
        const { port1, port2 } = new MessageChannel();
        port1.onmessage = () => resolve();
        setTimeout(resolve, 4500);
        try { worker.postMessage({ connected: true }, [port2]); } catch { resolve(); }
    });
}

// Служебный маяк (что открыли, как быстро) — по уже открытому соединению, а не своим рядом с первым. Уходят со страницы — сразу:
// ждать уже некогда.
export function beacon(url, data) {
    const body = new Blob([JSON.stringify(data)], { type: 'application/json' });
    const send = () => { try { navigator.sendBeacon?.(url, body); } catch {} };
    if (document.visibilityState !== 'visible') send();
    else whenConnected().then(send);
}
