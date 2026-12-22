// Меню-поповер у кнопки (`menu_controller`, `lib/deal-menu.js`): место и повторное нажатие.
const shut = new WeakMap(); // кнопка → когда её меню закрылось

// Под кнопкой от левого края, у правого края экрана — по правому; у нижнего — над кнопкой; не влезает никуда — где просторнее, со
// своей прокруткой, а не поверх кнопки. `data-align="end"` — по правому краю кнопки, пока влезает. Меню уже показано: нужны размеры.
function place(menu, anchor) {
    const r = anchor.getBoundingClientRect(), w = document.documentElement.clientWidth, h = innerHeight;
    menu.style.maxHeight = '';
    const under = h - r.bottom - 14, over = r.top - 14, tall = menu.offsetHeight;
    const below = tall <= under || (tall > over && under >= over);
    if (tall > (below ? under : over)) menu.style.maxHeight = `${below ? under : over}px`;
    menu.style.top = `${below ? r.bottom + 6 : r.top - 6 - menu.offsetHeight}px`;
    const end = menu.dataset.align === 'end' && r.right - menu.offsetWidth >= 8;
    const fits = ! end && r.left + menu.offsetWidth <= w - 8;
    menu.style.left = fits ? `${r.left}px` : '';
    menu.style.right = fits ? '' : `${Math.max(8, w - r.right)}px`;
}

// Нажатие по кнопке: открыть или закрыть. Открытое поповер гасит сам ещё до click — то же нажатие не открывает его снова.
// Возвращает, открылось ли.
export function toggleMenu(menu, anchor) {
    if (menu.matches(':popover-open')) { menu.hidePopover(); return false; }
    if (performance.now() - (shut.get(anchor) ?? -1000) < 250) return false;
    menu.addEventListener('beforetoggle', function closed(e) {
        if (e.newState !== 'closed') return;
        menu.removeEventListener('beforetoggle', closed);
        shut.set(anchor, performance.now());
    });
    menu.showPopover();
    place(menu, anchor);
    return true;
}
