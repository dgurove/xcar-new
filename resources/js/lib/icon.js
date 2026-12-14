// Значок по смыслу в JS — та же дверь, что `<x-ui.icon>` (`App\Support\Icon`, 14.12.2026): ссылка на символ спрайта `/icons.svg`,
// адрес спрайта с версией — из `<meta name="icons">` (`x-ui.layout`); без неё — тот же адрес без версии, сервер отдаёт его без
// вечного кэша. Словарь `icon-map.js` собирает `php artisan icons:build`.
// weight — 'fill' или 'bold', если он есть у смысла; attrs — свои атрибуты (`x`, `y`, размер внутри схемы). Своих `<svg>` с путями в скриптах нет: их ловит `scripts/icons-lint.php`.
import { ICONS } from './icon-map.js';

let sprite;

export function icon(name, cls = '', weight = '', attrs = '') {
    const [id, box] = (weight && ICONS[`${name}--${weight}`]) || ICONS[name] || [];
    if (!id) {
        console.warn('Нет значка', name);
        return '';
    }
    sprite ??= document.querySelector('meta[name="icons"]')?.content || '/icons.svg';
    return `<svg viewBox="${box}" class="i${cls ? ` ${cls}` : ''}" aria-hidden="true"${attrs ? ` ${attrs}` : ''}><use href="${sprite}#${id}"/></svg>`;
}
