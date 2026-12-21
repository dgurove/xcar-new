// Открытие документа, вариант «Б» (21.12.2026, владелец выбрал по макету `notes/mockups/doc-open-2026-12-21.html`: «открываешь
// документ, и он просто пустой, пока не прогрузится, не понимаешь, ждать или что»; как Quick Look в iOS). Сразу — лист на сером
// поле, у фото и PDF с размытой миниатюрой (`?thumb=1`, сервер уже отдаёт её для «✨ Распознать»), тонкая полоса загрузки под
// шапкой и «Загрузка 45 %» под листом. Пока документ открывается быстрее 0,3 с — ни полосы, ни слов, чтобы не мигало. 8 с без
// новых байтов — «Медленная связь» и «Повторить» (запрос не обрывается: пришёл — документ встаёт). Слой живёт поверх места
// документа (`.docs-body`), рисовальщики (`viewer.js`) его не стирают; готово — тает.
import { PAD } from './zoom';

const QUIET = 300;
const STALL = 8000;
const THUMB = /\/(files|attachments)\/\d+\/?$/;

const el = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined) node.textContent = text;
    return node;
};

// Миниатюра документа, если у адреса она есть: фото и сканы — ужатая картинка, PDF — первая страница.
function thumbOf(item) {
    if (!['image', 'pdf'].includes(item.type)) return null;
    try {
        const url = new URL(item.url, location.href);
        if (url.origin !== location.origin || !THUMB.test(url.pathname)) return null;
        url.search = '';
        url.searchParams.set('thumb', '1');
        return url.href;
    } catch { return null; }
}

/**
 * Слой ожидания над `box`. paper — показывать лист (бумага, фото); у таблицы и письма — только полоса и слова.
 * Возвращает { progress(loaded, total), done(until?), destroy() }.
 */
export function loading(box, item, { paper = true, retry = null } = {}) {
    const host = box.parentElement;
    if (!host) return { progress() {}, done() {}, destroy() {} };
    const layer = el('div', 'docs-load');
    const line = el('div', 'docs-load-line is-unknown');
    const state = el('div', 'docs-load-state', 'Загрузка');
    state.setAttribute('role', 'status');
    state.setAttribute('aria-live', 'polite');
    const slow = el('div', 'docs-load-slow');
    slow.append(el('span', null, 'Медленная связь'));
    if (retry) {
        const b = el('button', 'btn btn-quiet btn-s', 'Повторить');
        b.type = 'button';
        b.addEventListener('click', () => retry());
        slow.append(b);
    }
    let sheet = null;
    if (paper) {
        sheet = el('div', 'docs-load-sheet');
        sheet.style.setProperty('--pad', `${PAD}px`);
        if (item.type === 'image') sheet.style.setProperty('--ratio', '3 / 4');
        const thumb = thumbOf(item);
        if (thumb) {
            const img = new Image();
            img.alt = '';
            img.decoding = 'async';
            // Миниатюра — раньше самого файла: он качается с пониженным приоритетом (`viewer.js`).
            img.fetchPriority = 'high';
            img.onload = () => {
                if (img.naturalWidth && img.naturalHeight) sheet.style.setProperty('--ratio', `${img.naturalWidth} / ${img.naturalHeight}`);
                sheet.classList.add('has-thumb');
                place();
            };
            img.onerror = () => img.remove();
            img.src = thumb;
            sheet.append(img);
        }
        layer.append(sheet);
    }
    const foot = el('div', 'docs-load-foot');
    foot.append(state, slow);
    layer.append(line, foot);
    host.append(layer);

    // Слова и «Медленная связь» — под листом, но не ниже видимого места (низкая шторка на телефоне).
    const place = () => {
        const room = host.clientHeight;
        const under = sheet ? sheet.offsetTop + sheet.offsetHeight + 14 : Math.round(room * 0.4);
        foot.style.top = `${Math.max(PAD, Math.min(under, room - 64))}px`;
    };
    const watch = new ResizeObserver(place);
    watch.observe(host);
    place();

    let finished = false, stalled = null, wake = null, quiet = null, closing = null, gone = false;
    const restall = () => {
        clearTimeout(stalled);
        layer.classList.remove('is-stalled');
        stalled = setTimeout(() => layer.classList.add('is-stalled'), STALL);
    };
    // Быстрое открытие — без полосы и слов.
    quiet = setTimeout(() => layer.classList.add('is-shown'), QUIET);
    restall();

    const destroy = () => {
        if (gone) return;
        gone = true;
        clearTimeout(stalled);
        clearTimeout(quiet);
        clearTimeout(closing);
        wake?.disconnect();
        watch.disconnect();
        layer.remove();
    };
    const finish = () => {
        if (finished) return;
        finished = true;
        clearTimeout(stalled);
        clearTimeout(quiet);
        wake?.disconnect();
        line.classList.remove('is-unknown');
        line.style.width = '100%';
        layer.classList.add('is-done');
        closing = setTimeout(destroy, 320);
    };

    return {
        // Доля известна — «Загрузка 45 %»; сжатый ответ или без размера — «Загрузка» и бегущая полоса.
        progress(loaded, total) {
            if (finished) return;
            restall();
            if (total > 0 && loaded <= total) {
                const p = loaded >= total ? 100 : Math.min(99, Math.floor(loaded / total * 100));
                line.classList.remove('is-unknown');
                line.style.width = `${p}%`;
                state.textContent = `Загрузка ${p} %`;
            }
        },
        // until — подождать, пока документ правда нарисован (первая страница PDF), но не дольше 2 с.
        done(until = null) {
            if (finished) return;
            if (!until || until()) { finish(); return; }
            wake = new MutationObserver(() => { if (until()) finish(); });
            wake.observe(box, { childList: true, subtree: true });
            setTimeout(finish, 2000);
        },
        destroy,
    };
}

/**
 * Ответ сервера, прочитанный целиком с долей в `load`: тот же вид, что у Response (ok, status, headers, url, redirected,
 * arrayBuffer, text, blob). Сжатый ответ (Content-Encoding) — без доли: Content-Length там не про эти байты.
 */
export async function readAll(res, load) {
    const total = res.headers.get('Content-Encoding') ? 0 : Number(res.headers.get('Content-Length')) || 0;
    let blob;
    if (res.body && load) {
        const reader = res.body.getReader(), chunks = [];
        let got = 0;
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            chunks.push(value);
            got += value.length;
            load.progress(got, total);
        }
        blob = new Blob(chunks, { type: res.headers.get('Content-Type') || '' });
    } else blob = await res.blob();
    return {
        ok: res.ok, status: res.status, headers: res.headers, url: res.url, redirected: res.redirected, body: null,
        blob: async () => blob, arrayBuffer: () => blob.arrayBuffer(), text: () => blob.text(),
    };
}
