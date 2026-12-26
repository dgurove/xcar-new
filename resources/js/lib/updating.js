// Заставка «Обновляем XCAR» на время выкладки (18.11.2026, владелец: «каждый раз, когда деплою, им кажется, что сервер
// упал, всё сломалось»). Сайт и хаб событий — один контейнер, при выкладке он заменяется и секунд двадцать не отвечает.
// За пару секунд до этого `deploy.sh` зовёт `release:announce`, всем открытым окнам приходит событие `release`:
// поверх экрана встаёт заставка (модальное окно браузера — над шторками и окном машины, под ним ничего не нажать), страница под ней не трогается —
// набранное, прокрутка, открытые листы на месте. Окно само спрашивает `/up`: сайт пропал и снова ответил дважды подряд
// — «Готово», заставка уходит, поток событий открывается заново. Выкладка не состоялась (сайт так и не пропал) — уходит
// через минуту; дольше пяти минут не висит никогда: дальше обычные «Нет связи» и «Повторить».
// Минута — от объявления, а не от получения (26.12.2026): телефон, спавший во время выкладки, получает событие из истории
// хаба, когда всё давно кончилось, и заставка минуту закрывала живой сайт. Возраст — по часам сервера (`Date` ответа `/up`),
// часы телефона бывают неверны; сервер не ответил — выкладка идёт, заставка встаёт.
import { ask } from './calm';

const EVERY = 1200, CALM = 60_000, LIMIT = 300_000, MARKS = ['/images/xcar-mark.svg', '/images/xcar-mark-white.svg'];

let box = null;

export function updating() {
    document.addEventListener('live:release', async (e) => {
        const at = e.detail?.at;
        if (at && ageBy((await up()).response, at) > CALM) return;
        start(at);
    });
    // Знак — заранее: когда заставка понадобится, сервер картинку уже не отдаст.
    const warm = () => MARKS.forEach((src) => { new Image().src = src; });
    (window.requestIdleCallback ?? ((f) => setTimeout(f, 3000)))(warm);
}

// Обычными cookie, а не `omit`: без них Safari заводит отдельное соединение (`lib/calm.js`).
const up = () => ask(`/up?t=${Date.now()}`, { cache: 'no-store' }, 4000);

// Сколько прошло от объявления по часам сервера; не ответил или времени нет — null.
const ageBy = (response, at) => {
    const now = at && response?.ok ? Date.parse(response.headers.get('Date') ?? '') : 0;
    return now ? Math.max(0, now - at) : null;
};

function start(at) {
    if (box) return;
    const focused = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;
    const keys = (e) => { e.preventDefault(); e.stopPropagation(); };
    // Модальное окно браузера: всё под ним, и открытые шторки тоже, не нажимается и не получает клавиш.
    box = document.createElement('dialog');
    box.className = 'updating';
    box.setAttribute('role', 'status');
    box.innerHTML = `
        <div class="updating-box">
            <span class="updating-mark">
                <svg class="updating-ring" viewBox="0 0 96 96" aria-hidden="true"><circle cx="48" cy="48" r="45" pathLength="100"/></svg>
                <img class="on-light" src="${MARKS[0]}" alt="" width="44" height="44"><img class="on-dark" src="${MARKS[1]}" alt="" width="44" height="44">
            </span>
            <p class="updating-title"><span data-on="run">Обновляем XCAR</span><span data-on="done">Готово</span></p>
            <p class="updating-sub">Меньше минуты, всё останется на месте</p>
        </div>`;
    // В `<html>`, не в `<body>`: переход Turbo и живой морф заставку не снимут.
    document.documentElement.append(box);
    let shown = true;
    const el = box;
    const raise = () => { try { if (el.open) el.close(); el.showModal(); } catch {} };
    raise();
    el.addEventListener('cancel', (e) => e.preventDefault());
    el.addEventListener('close', () => shown && queueMicrotask(() => shown && !el.open && raise()));
    // Шторка, открывшаяся позже (вопрос при входе), встала бы над заставкой — поднимаем заставку снова.
    const raising = setInterval(() => { if (shown && !el.contains(document.elementFromPoint(innerWidth / 2, innerHeight / 2))) raise(); }, 300);
    document.addEventListener('keydown', keys, true);
    requestAnimationFrame(() => requestAnimationFrame(() => box?.classList.add('is-open')));

    const began = Date.now();
    let down = false, oks = 0;
    const finish = (done) => {
        document.removeEventListener('keydown', keys, true);
        clearInterval(raising);
        if (done) el.classList.add('is-done');
        setTimeout(() => {
            el.classList.add('is-leaving');
            const gone = () => { shown = false; el.remove(); if (box === el) box = null; };
            el.addEventListener('transitionend', (e) => e.target === el && gone(), { once: true });
            setTimeout(gone, 900);
            // Поток событий — сразу, не дожидаясь своей паузы между попытками; поле, где печатали, — снова в фокусе.
            const topics = document.querySelector('meta[name="mercure-topics"]')?.content;
            if (done && topics) document.dispatchEvent(new CustomEvent('live:retopic', { detail: { topics } }));
            if (focused?.isConnected) focused.focus({ preventScroll: true });
        }, done ? 900 : 0);
    };
    const tick = async () => {
        const { response, silent } = await up();
        const ok = !!response?.ok;
        const spent = Date.now() - began;
        // Первый запрос проснувшегося телефона мог не пройти — возраст объявления узнаём и здесь.
        const age = ageBy(response, at) ?? spent;
        if (ok) oks++; else { down = true; oks = 0; }
        if (down && oks >= 2) return finish(true);
        if ((!down && age > CALM) || spent > LIMIT) return finish(false);
        setTimeout(tick, silent ? 5000 : EVERY);
    };
    setTimeout(tick, EVERY);
}
