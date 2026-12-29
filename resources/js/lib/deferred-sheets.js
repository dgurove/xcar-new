// Шторки страницы и окна машины фоном (20.12.2026, `App\Offers\DeferredSheets`; владелец: «догружать фоном»). Сервер ставит
// пустой `<dialog data-deferred="[кусок, аргументы]" data-deferred-from="/offers/N/sheets">` вместо шторки, которую сейчас не
// открывают; здесь через секунду покоя все пустые одного адреса уходят одним запросом и встают на место по `id`. Нажали раньше —
// `openSheet` ждёт тот же запрос (`ready`). Морф страницы ставит пустые снова (закрытые шторки должны прийти свежими) — тогда
// ещё один запрос; открытую загруженную шторку морф не трогает.
import { request } from './http';
import { onMorphElement } from './morph-guard';
import { refreshPage } from '../live';
import { sheetsFrom } from '../sheet';

const QUIET = 1000;
const pending = new Map(); // адрес → обещание ответа
let timer = 0;
let touchedAt = 0;

const holes = () => [...document.querySelectorAll('dialog[data-deferred]')];

// Пустые одного адреса → один запрос. Ответ ставит каждую шторку на место её пустой; шторки в окне машины отвечают в окно,
// как и стоявшие в нём сразу (`detail_controller` `settle`, `ensureSheets` в emit_controller).
function load(from) {
    if (pending.has(from)) return pending.get(from);
    const list = holes().filter((d) => d.dataset.deferredFrom === from);
    if (!list.length) return Promise.resolve(true);
    const want = Object.fromEntries(list.map((d) => [d.id, JSON.parse(d.dataset.deferred)]));
    const url = `${from}${from.includes('?') ? '&' : '?'}q=${encodeURIComponent(JSON.stringify(want))}`;
    const done = request(url, { accept: 'text/html', quiet: true }).then(async (response) => {
        if (!response) return false;
        const tpl = document.createElement('template');
        tpl.innerHTML = await response.text();
        // Шторка в ответе — сама или в своей обёртке (`x-car.edit-sheet`): берём верхние, вложенные едут с ними.
        for (const fresh of [...tpl.content.querySelectorAll('dialog[id]')].filter((d) => !d.parentElement?.closest('dialog'))) {
            // Та же шторка дважды на странице (одна кнопка в двух местах) — каждой пустой свою копию.
            for (const hole of list.filter((d) => d.id === fresh.id && d.isConnected)) {
                const copy = fresh.cloneNode(true);
                if (hole.closest('turbo-frame#detail')) copy.querySelectorAll('form:not([data-turbo-frame])').forEach((f) => { f.dataset.turboFrame = 'detail'; });
                hole.replaceWith(copy);
            }
        }
        // Stimulus подключает контроллеры шторок своим наблюдателем — до открытия пусть успеет.
        await new Promise((ok) => requestAnimationFrame(() => requestAnimationFrame(ok)));
        return true;
    }).finally(() => pending.delete(from));
    pending.set(from, done);
    return done;
}

function loadAll() {
    return Promise.all([...new Set(holes().map((d) => d.dataset.deferredFrom))].map(load));
}

// Пустая шторка открыта нажатием: дождаться ответа и вернуть настоящую. Ответ пришёл без неё — её больше нет (вывоз успели
// закрыть): страница обновляется; null — и тогда, и при обрыве.
async function ready(dialog) {
    const { id } = dialog;
    const answered = await load(dialog.dataset.deferredFrom);
    const fresh = document.getElementById(id);
    if (fresh && !fresh.hasAttribute('data-deferred')) return fresh;
    if (answered) { window.toast?.('Данные уже изменились'); refreshPage(); } else window.toast?.('Нет связи', 'danger');
    return null;
}

function schedule() {
    clearTimeout(timer);
    if (!document.querySelector('dialog[data-deferred]')) return;
    timer = setTimeout(function tick() {
        // Палец, прокрутка, набор — ещё секунда; скрытая вкладка подождёт, пока её покажут.
        const quiet = performance.now() - touchedAt;
        if (document.visibilityState !== 'visible') return;
        if (quiet < QUIET) { timer = setTimeout(tick, QUIET - quiet); return; }
        loadAll();
    }, QUIET);
}

export function deferredSheets() {
    sheetsFrom(ready);
    for (const name of ['pointerdown', 'keydown', 'wheel']) addEventListener(name, () => { touchedAt = performance.now(); }, { passive: true, capture: true });
    addEventListener('scroll', () => { touchedAt = performance.now(); }, { passive: true, capture: true });
    for (const name of ['turbo:load', 'turbo:frame-render', 'turbo:morph']) document.addEventListener(name, schedule);
    // Поток (`turbo-stream` морфом «Продажи») мог поставить пустые на место загруженных.
    document.addEventListener('turbo:before-stream-render', () => setTimeout(schedule, 0));
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') schedule(); });
    // Открытую загруженную шторку пустой не заменять: человек в ней.
    onMorphElement((event) => {
        const el = event.target;
        if (el instanceof HTMLDialogElement && el.open && event.detail?.newElement?.hasAttribute?.('data-deferred')) event.preventDefault();
    });
    schedule();
}
