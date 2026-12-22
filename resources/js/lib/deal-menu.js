// «Это…» — файл чата сделки в сделку (10.12.2026, `Chats\Actions\FileToDeal`; владелец выбрал из макетов выпадающий список у
// кнопки сверху просмотра): общее `.menu` с видами строками, уже лёг этим видом — галка; в просмотре фото — в тёмной теме.
// Один кусок для просмотра фото (`chat_controller#view`) и документа (`docs_controller`).
// Виды и слова — те же, что `FileToDeal::KINDS`.
import { post } from './http';
import { icon } from './icon';
import { toggleMenu } from './menu-place';

export const DEAL_KINDS = [
    ['passport', 'Паспорт'],
    ['reg', 'Прописка'],
    ['card', 'Реквизиты организации'],
    ['contract', 'Договор'],
    ['payment', 'Документ об оплате'],
];

// Кнопка «Это… ⌄»: значок листа, слово и стрелка вниз.
export const DEAL_BUTTON = `${icon('document')}<span>Это…</span>${icon('unfold', 'deal-chev')}`;

let menu = null;

/**
 * Меню у кнопки; нажатие по виду — onPick(key). Открыто — закрыть (повторное нажатие кнопки). host — окно, в котором кнопка: вне
 * модального окна меню было бы неактивно.
 */
export function dealMenu({ anchor, host = document.body, current = '', onPick }) {
    if (menu?.matches(':popover-open')) { menu.hidePopover(); return; }
    menu?.remove();
    const m = menu = document.createElement('div');
    m.className = host.matches('.lightbox') ? 'menu dark' : 'menu';
    m.setAttribute('role', 'menu');
    m.popover = 'auto';
    m.dataset.align = 'end';
    m.innerHTML = '<div class="menu-head">Положить в сделку как</div>';
    for (const [key, label] of DEAL_KINDS) {
        const b = Object.assign(document.createElement('button'), { type: 'button', className: 'menu-item text-base', textContent: label });
        b.setAttribute('role', 'menuitem');
        if (key === current) b.setAttribute('aria-current', 'true');
        b.addEventListener('click', () => { m.hidePopover(); onPick(key, label); });
        m.append(b);
    }
    // Нажатия и Esc — меню, а не просмотру фото под ним: тот закрылся бы.
    for (const name of ['pointerdown', 'click']) m.addEventListener(name, (e) => e.stopPropagation());
    const esc = (e) => { if (e.key === 'Escape') e.stopPropagation(); };
    m.addEventListener('toggle', (e) => {
        if (e.newState !== 'closed') return;
        document.removeEventListener('keydown', esc, true);
        m.remove();
    });
    host.append(m);
    if (toggleMenu(m, anchor)) document.addEventListener('keydown', esc, true);
    else m.remove();
}

export const closeDealMenu = () => { if (menu?.matches(':popover-open')) menu.hidePopover(); };

/**
 * Положить файл в сделку: POST `{файл}/deal` с видом. Ответ — { toast, open, mark } или null (ошибка уже тостом).
 * 422 — отказ словами сервера («Сейчас оплату не ждём…»).
 */
export async function fileToDeal(fileUrl, as) {
    const form = new FormData();
    form.append('as', as);
    const r = await post(`${fileUrl.replace(/[?#].*$/, '')}/deal`, form, { statuses: [422] });
    if (!r) return null;
    const data = await r.json().catch(() => ({}));
    if (!r.ok) { window.toast?.(data.message || 'Не получилось', 'danger'); return null; }
    if (data.toast) window.toast?.(data.toast);

    return data;
}

/**
 * Открыть сделку: в XCAR Chat — шторкой поверх чата (ссылка с `data-deal-sheet`, её ловит `deal_sheet_controller`), иначе —
 * переходом.
 */
export function openDeal(url) {
    if (!url) return;
    if (document.querySelector('[data-controller~="deal-sheet"]')) {
        const a = Object.assign(document.createElement('a'), { href: url });
        a.dataset.dealSheet = '';
        a.dataset.turbo = 'false';
        a.hidden = true;
        document.body.append(a);
        a.click();
        a.remove();
        return;
    }
    if (window.Turbo) window.Turbo.visit(url); else location.href = url;
}
