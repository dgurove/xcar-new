// Прочитано и срок вышел: маячки уведомлений и предложений, таймеры.
import * as Turbo from '@hotwired/turbo';
import { refreshRows } from '../live';
import { csrf } from '../lib/http';

// Таймер дошёл до нуля: всё, что помечено data-closes-with-timer, гаснет сразу
// (форма цены, кнопка «Подтвердить»), а через три секунды перечитывается — сервер решает по времени (bidsOpen),
// состояния «закрыт» нет. Таймер в строке списка — только его строки (`refreshRows`): у списка CRM часы в каждой строке,
// и весь список (28 тыс. узлов) перерисовывался на каждом истёкшем сроке (аудит 20.10.2026). Вне строк — страница.
export function timerDone() {
    let planned = null;
    const keys = new Set();
    let page = false;
    document.addEventListener('timer:done', (e) => {
        const row = e.target.closest?.('[data-detail-key]');
        if (row && !row.closest('turbo-frame#detail, dialog')) keys.add(row.dataset.detailKey);
        else page = true;
        // Мягкий срок («только вам» эксклюзива) приём не закрывает: только перечитать.
        if (!e.target.hasAttribute?.('data-timer-soft')) document.querySelectorAll('[data-closes-with-timer]').forEach((el) => {
            if (el.matches('button, a')) { el.classList.add('btn-quiet'); el.classList.remove('btn-accent'); el.setAttribute('aria-disabled', 'true'); el.style.pointerEvents = 'none'; }
            else el.hidden = true;
        });
        if (!e.target.hasAttribute?.('data-timer-soft')) document.querySelectorAll('[data-shows-when-closed]').forEach((el) => { el.hidden = false; });
        clearTimeout(planned);
        planned = setTimeout(() => {
            if (document.querySelector('form[data-dirty], dialog:modal')) return;
            if (page) Turbo.visit(location.href, { action: 'replace' });
            else if (keys.size) refreshRows([...keys]);
            keys.clear();
            page = false;
        }, 3000);
    });
}

// «Просмотрено» на карточках сайта (`ReadOffer`): открыли предложение с карточки или строки списка — метка встаёт сразу
// (снимок Turbo для «Назад» уже с ней), а сервер узнаёт маячком: страницу и окно строки Turbo часто берёт из предзагрузки,
// и настоящий запрос до сервера не доходит. Закладка, «Подтвердить», стрелки кадров — не открытие.
export function offerRead() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        const card = link?.closest('[data-viewed-key]');
        if (!card || card.hasAttribute('data-viewed')) return;
        const n = card.dataset.viewedKey;
        const href = link.getAttribute('href');
        if (!new RegExp(`(/offers/${n}|[?&]peek=${n})([?#&]|$)`).test(href)) return;
        card.setAttribute('data-viewed', '');
        const body = new FormData();
        body.append('_token', csrf());
        navigator.sendBeacon(`/offers/${n}/read`, body);
    }, true);
}

// Уведомление открывает объект сразу (без промежуточной страницы); прочитанность
// уходит маячком, чтобы переход не ждал.
export function noticeSeen() {
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-notice]');
        if (!link) return;
        const body = new FormData();
        body.append('_token', csrf());
        if (link.dataset.noticeVia) body.append('via', link.dataset.noticeVia);
        navigator.sendBeacon(`/account/notifications/${link.dataset.notice}/opened`, body);
        // Прочитано сразу: точка гаснет (в ленте — прозрачной, чтобы текст не съехал), заголовок — обычным.
        link.querySelectorAll('.rounded-full.bg-accent').forEach((dot) => dot.classList.replace('bg-accent', 'bg-transparent'));
        link.querySelector('.flex-1.font-medium')?.classList.remove('font-medium');
    }, true);
}
