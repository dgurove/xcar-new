import { openSheet, closeSheet, outside } from './sheet';
import { copyText } from './lib/clipboard';

// Номер телефона и почта — по нажатию окошко «Скопировать / Позвонить» и «Скопировать / Написать» (11.11.2026, владелец: «по
// нажатию на номер хотят скопировать, а не позвонить»; «кнопки „Позвонить“ везде убрать»; 07.12.2026: «почту тоже не в почтовый
// клиент, а это окошко, везде»). Одна дверь на все хосты: любая ссылка `tel:` и `mailto:` — `x-ui.tel`, `x-ui.email`, номера и
// адреса в чатах (`Support\Linkify`), ссылки в самих письмах (`frame_controller` зовёт `contactLinks` у документа письма), что
// угодно ещё. «Позвонить» / «Написать» внутри — настоящая ссылка с data-tel-direct, её не перехватываем.
export function telSheet() {
    contactLinks(document);
}

/** Перехват ссылок `tel:` и `mailto:` в документе — и в документе письма в рамке (одного происхождения с нами). */
export function contactLinks(doc) {
    if (!doc || doc.__contactLinks) return;
    doc.__contactLinks = true;
    doc.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest?.('a[href^="tel:" i], a[href^="mailto:" i]');
        if (!a || a.hasAttribute('data-tel-direct')) return;
        e.preventDefault();
        e.stopPropagation();
        if (/^mailto:/i.test(a.getAttribute('href'))) openMail(a); else openTel(a);
    }, true);
}

function openTel(a) {
    const href = a.getAttribute('href');
    const shown = a.textContent.replace(/\s+/g, ' ').trim();
    // Свой вид номера у ссылки с подписью (пилюля «Роман К. +7 900 …») — data-tel; иначе текст ссылки, если это номер.
    const number = a.dataset.tel || (/\d{5,}/.test(shown.replace(/\D/g, '')) && shown.length <= 24 ? shown : href.slice(4));
    sheet({ title: number, href, action: 'Позвонить', copied: 'Номер скопирован', nums: true });
}

function openMail(a) {
    const href = a.getAttribute('href');
    // Адрес — из самой ссылки (у строки «Почта hello@xcar.ru» текст длиннее адреса), без «?subject=…».
    let address = href.slice(7).split('?')[0];
    try { address = decodeURIComponent(address); } catch {}
    address = address.split(',')[0].trim();
    if (!address) return;
    sheet({ title: address, href, action: 'Написать', copied: 'Адрес скопирован', nums: false });
}

function sheet({ title, href, action, copied, nums }) {
    document.getElementById('tel-sheet')?.remove();
    const d = document.createElement('dialog');
    d.id = 'tel-sheet';
    d.className = 'sheet';
    d.dataset.turboTemporary = '';
    d.innerHTML = `
        <h2 class="mb-5 text-lg break-all"></h2>
        <div class="flex flex-col gap-2">
            <button type="button" class="btn btn-accent btn-block" data-copy>Скопировать</button>
            <a class="btn btn-quiet btn-block" data-tel-direct></a>
            <button type="button" class="btn btn-ghost btn-block" data-cancel>Отмена</button>
        </div>`;
    const h = d.querySelector('h2');
    h.textContent = title;
    h.classList.toggle('nums', nums);
    const direct = d.querySelector('[data-tel-direct]');
    direct.textContent = action;
    direct.setAttribute('href', href);
    d.querySelector('[data-copy]').addEventListener('click', async () => {
        await copyText(title, copied);
        closeSheet(d);
    });
    direct.addEventListener('click', () => setTimeout(() => closeSheet(d), 50));
    d.querySelector('[data-cancel]').addEventListener('click', () => closeSheet(d));
    d.addEventListener('click', (e) => { if (outside(d, e)) closeSheet(d); });
    d.addEventListener('cancel', (e) => { e.preventDefault(); closeSheet(d); });
    d.addEventListener('close', () => d.remove());
    document.body.append(d);
    openSheet(d, { history: false });
}
