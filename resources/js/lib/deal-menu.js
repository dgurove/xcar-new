// «Это…» — файл чата сделки в сделку (10.12.2026, `Chats\Actions\FileToDeal`; владелец выбрал из макетов выпадающий список у
// кнопки сверху просмотра). Меню тёмное, как контекстное iOS: подпись «Положить в сделку как» и виды строками; уже лёг этим видом —
// галка. Один кусок для просмотра фото (`chat_controller#view`) и документа (`docs_controller`).
// Виды и слова — те же, что `FileToDeal::KINDS`.
import { post } from './http';
import { icon } from './icon';

export const DEAL_KINDS = [
    ['passport', 'Паспорт'],
    ['reg', 'Прописка'],
    ['card', 'Реквизиты организации'],
    ['contract', 'Договор'],
    ['payment', 'Документ об оплате'],
];


// Кнопка «Это… ⌄»: значок листа, слово и стрелка вниз.
export const DEAL_BUTTON = `${icon('document')}<span>Это…</span>${icon('unfold', 'deal-chev')}`;

let shut = null;

/** Открыть меню у кнопки; нажатие по виду — onPick(key). Открыто — закрыть (повторное нажатие кнопки). */
export function dealMenu({ anchor, host = document.body, current = '', onPick }) {
    if (shut) { const was = shut.anchor === anchor; shut(); if (was) return; }
    const menu = document.createElement('div');
    menu.className = 'deal-menu';
    menu.setAttribute('role', 'menu');
    menu.innerHTML = '<div class="deal-menu-cap">Положить в сделку как</div>';
    for (const [key, label] of DEAL_KINDS) {
        const b = document.createElement('button');
        b.type = 'button';
        b.setAttribute('role', 'menuitem');
        b.className = key === current ? 'is-on' : '';
        b.innerHTML = `<span>${label}</span>${key === current ? icon('selected') : ''}`;
        b.addEventListener('click', (e) => { e.stopPropagation(); close(); onPick(key, label); });
        menu.append(b);
    }
    menu.addEventListener('pointerdown', (e) => e.stopPropagation());
    menu.addEventListener('click', (e) => e.stopPropagation());
    // Под кнопкой, правым краем по ней — в координатах окна-хозяина (просмотр фото во весь экран, шторка документов: у неё
    // бывает сдвиг перетаскиванием, и fixed внутри сдвинутого узла уехал бы).
    const place = () => {
        const r = anchor.getBoundingClientRect();
        const h = host.getBoundingClientRect();
        menu.style.top = `${Math.round(r.bottom - h.top + 8)}px`;
        menu.style.right = `${Math.max(8, Math.round(h.right - r.right))}px`;
    };
    host.append(menu);
    place();
    anchor.classList.add('is-open');
    const away = (e) => { if (!menu.contains(e.target) && !anchor.contains(e.target)) close(); };
    const esc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); close(); } };
    function close() {
        menu.remove();
        anchor.classList.remove('is-open');
        document.removeEventListener('pointerdown', away, true);
        document.removeEventListener('keydown', esc, true);
        window.removeEventListener('resize', place);
        shut = null;
    }
    close.anchor = anchor;
    shut = close;
    setTimeout(() => {
        document.addEventListener('pointerdown', away, true);
        document.addEventListener('keydown', esc, true);
        window.addEventListener('resize', place);
    });
    return close;
}

export const closeDealMenu = () => shut?.();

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
