// Выпадающее у кнопки — одно на всё приложение: меню (`menu_controller`), «⋯» и фильтры поповером (`sheet_controller`),
// календарь (`date_controller`), «Это…» (`lib/deal-menu.js`). Открыть, поставить, держать у кнопки, закрыть повторным нажатием.
// Место получает CSS переменными --pop-* (`.menu, .sheet[popover], .date-pop`).
const EDGE = 8;
const shut = new WeakMap(); // кнопка → когда её поповер закрылся

export const popped = (el) => el.hasAttribute('popover') && el.matches(':popover-open');

// over — из угла самой кнопки, как меню действий iOS 26, иначе под ней. Не хватает места — в другую сторону, если там просторнее;
// room — сколько снизу достаточно, чтобы не переворачиваться (дальше листается). end — правым краем по кнопке.
function place(el, anchor, { over = false, end = false, room = Infinity, gap = 6 }) {
    const r = anchor.getBoundingClientRect(), w = document.documentElement.clientWidth, h = innerHeight, wide = el.offsetWidth;
    const top = over ? r.top : r.bottom + gap, bottom = over ? r.bottom : r.top - gap;
    const down = h - top - EDGE, up = bottom - EDGE;
    const rise = down < Math.min(el.scrollHeight, room) && up > down;
    const right = end || (over ? r.left + r.width / 2 > w / 2 : r.left + wide > w - EDGE);
    const set = (name, value) => el.style.setProperty(`--pop-${name}`, value);
    set('top', rise ? 'auto' : `${Math.max(EDGE, top)}px`);
    set('bottom', rise ? `${Math.max(EDGE, h - bottom)}px` : 'auto');
    set('max', `${Math.max(160, rise ? up : down)}px`);
    set('left', `${Math.max(EDGE, Math.min(right ? r.right - wide : r.left, w - wide - EDGE))}px`);
    set('origin', `${right ? 'right' : 'left'} ${rise ? 'bottom' : 'top'}`);
}

// Нажатие по кнопке: открыть или закрыть. Открытое браузер гасит сам ещё до click по кнопке — то же нажатие его не открывает.
// swallow — касание мимо только закрывает и дальше не идёт, как в iOS 26: иначе нажалось бы то, что под пальцем.
// Возвращает, открылось ли.
export function togglePop(el, anchor, { swallow = false, ...where } = {}) {
    if (popped(el)) { el.hidePopover(); return false; }
    if (performance.now() - (shut.get(anchor) ?? -Infinity) < 300) return false;
    el.showPopover({ source: anchor });
    const move = (e) => { if (anchor.isConnected && !(e?.target instanceof Node && el.contains(e.target))) place(el, anchor, where); };
    const down = (e) => {
        if (!popped(el)) { off(); return; }
        if (el.contains(e.target) || anchor.contains(e.target)) return;
        const stop = (c) => { c.preventDefault(); c.stopPropagation(); };
        addEventListener('click', stop, { capture: true, once: true });
        setTimeout(() => removeEventListener('click', stop, { capture: true }), 700);
    };
    // Страница сменилась при открытом меню (24.12.2026, «Написать» в «⋯» подтверждения открывало чат): узел ушёл из DOM, а события
    // закрытия браузер в этом случае не шлёт — `down` оставался и съедал каждое нажатие на следующем экране.
    const off = () => {
        el.removeEventListener('beforetoggle', closed);
        document.removeEventListener('turbo:render', gone);
        removeEventListener('scroll', move, { capture: true });
        removeEventListener('resize', move);
        removeEventListener('pointerdown', down, true);
    };
    const gone = () => { if (!popped(el)) off(); };
    const closed = (e) => {
        if (e.newState !== 'closed') return;
        shut.set(anchor, performance.now());
        off();
    };
    move();
    el.addEventListener('beforetoggle', closed);
    document.addEventListener('turbo:render', gone);
    addEventListener('scroll', move, { capture: true, passive: true });
    addEventListener('resize', move);
    if (swallow) addEventListener('pointerdown', down, true);
    return true;
}
