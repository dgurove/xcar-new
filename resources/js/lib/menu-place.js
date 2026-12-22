// Место меню-поповера у кнопки (`menu_controller`, `lib/deal-menu.js`): под ней от левого края, у правого края экрана — по
// правому; у нижнего — над кнопкой. `data-align="end"` — по правому краю кнопки, пока влезает. Меню уже показано: нужны размеры.
export function placeMenu(menu, anchor) {
    const r = anchor.getBoundingClientRect(), w = document.documentElement.clientWidth, h = innerHeight;
    const below = r.bottom + 6 + menu.offsetHeight <= h - 8;
    menu.style.top = `${below ? r.bottom + 6 : Math.max(8, r.top - 6 - menu.offsetHeight)}px`;
    const end = menu.dataset.align === 'end' && r.right - menu.offsetWidth >= 8;
    const fits = ! end && r.left + menu.offsetWidth <= w - 8;
    menu.style.left = fits ? `${r.left}px` : '';
    menu.style.right = fits ? '' : `${Math.max(8, w - r.right)}px`;
}
