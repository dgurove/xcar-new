// Нажатие: отклик под пальцем, занятая кнопка, форма уходит один раз, шторка закрывается после отправки.
import * as Turbo from '@hotwired/turbo';
import { closeSheet } from '../sheet';
import { startSending, stopAll } from '../lib/sending';

// Нажатое держится, пока не приедет экран: класс is-pending на карточке, строке,
// кнопке или табе с момента turbo:click до рендера (стили — блок «нажатие» в kit/press.css).
// Кнопка отправки получает aria-busy — кольцо вместо текста. Ссылка или GET-форма
// из открытой шторки закрывает её сама: при morph-визите Turbo диалог не трогает.
export function pressFeedback() {
    const clear = () => document.querySelectorAll('.is-pending').forEach((el) => el.classList.remove('is-pending'));
    document.addEventListener('turbo:click', (event) => {
        event.target.closest('.card, .row, .chat-row, .search-link, .stat, .pill, .btn, .tab, .header-btn')?.classList.add('is-pending');
        const dialog = event.target.closest('dialog[open]');
        if (!dialog?.matches(':modal')) return;
        const link = event.target.closest('a[href]');
        // Ссылка во фрейм внутри той же шторки (окно писем: «Ответить», шаблон) — фрейм и грузится, шторка живёт.
        const frame = link?.closest('turbo-frame');
        const into = link?.dataset.turboFrame ?? frame?.getAttribute('target') ?? frame?.id;
        if (frame && dialog.contains(frame) && into && into !== '_top' && dialog.querySelector(`#${CSS.escape(into)}`)) return;
        // Запись шторки в истории снимается до визита, иначе «назад» вернёт на шторку.
        event.preventDefault();
        event.detail.originalEvent.preventDefault();
        closeSheet(dialog).then(() => Turbo.visit(event.detail.url, { action: link?.dataset.turboAction || 'advance' }));
    });
    // press:clear — запрос остановлен без отрисовки (429 в net.js): нажатое иначе так и висело бы бледным.
    for (const name of ['turbo:before-render', 'turbo:load', 'turbo:fetch-request-error', 'turbo:before-cache', 'press:clear']) document.addEventListener(name, clear);
    // Нажатие на плитку или строку-ссылку — класс is-pressed под пальцем, вместо .card:has(a:active): тот WebKit
    // пересчитывал у всех плиток на каждое касание. Палец поехал (прокрутка) — нажатия нет.
    let pressed = null;
    const release = () => { pressed?.classList.remove('is-pressed'); pressed = null; };
    document.addEventListener('pointerdown', (event) => {
        release();
        const link = event.target.closest?.('a[href]');
        const host = link?.closest('.card, .row');
        if (!host) return;
        if (host.matches('.card') ? (link.parentElement === host || link.closest('.card-media, .card-title')) : link.parentElement === host) {
            pressed = host;
            host.classList.add('is-pressed');
        }
    }, { passive: true });
    for (const name of ['pointerup', 'pointercancel']) document.addEventListener(name, release, { passive: true });
    addEventListener('scroll', release, { capture: true, passive: true });
    // Форма, что уже отправляется, второй раз не уходит: двойной тап, Enter, отправка из скрипта (меню, autosubmit,
    // дата, «Сохранить изменения») — Turbo на повторе отменил бы первый запрос, а тот к серверу уже мог дойти.
    // GET (фильтр, поиск) — как прежде, новый заменяет старый. Минута без ответа — замок снимается сам.
    document.addEventListener('turbo:submit-start', (event) => {
        event.detail.formSubmission.submitter?.setAttribute('aria-busy', 'true');
        if (event.detail.formSubmission.method.toLowerCase() !== 'get') event.target.dataset.sending = String(Date.now());
    });
    document.addEventListener('turbo:submit-end', (event) => { delete event.target.dataset.sending; });
    // Ответа нет дольше мгновения — видно, что идёт (07.12.2026, Андрей: «жму „Взять“ — нихера не происходит»; ответ шёл 5 с,
    // экран стоял как был, он уходил к следующей машине): окно машины бледнеет и не нажимается, сверху «Сохраняем…» до ответа.
    // Письмо («Отправить», `compose_send_controller`) показывает своё.
    // Снимается слушателем на самой форме, а не на document (08.12.2026, Андрей: окно Haval бледное, ничего не нажать): живое
    // обновление успевало заменить форму до ответа, `turbo:submit-end` уходил с оторванного узла и до document не всплывал —
    // окно оставалось «Сохраняем…» навсегда, на всех машинах. Подстраховка — новая страница или минута без ответа.
    document.addEventListener('turbo:submit-start', (event) => {
        const form = event.target;
        if (event.detail.formSubmission.method.toLowerCase() === 'get' || form.matches?.('[data-controller~="compose-send"]')) return;
        form.addEventListener('turbo:submit-end', startSending(form.closest('turbo-frame#detail')), { once: true });
    });
    document.addEventListener('turbo:load', stopAll);
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.dataset?.sending || Date.now() - Number(form.dataset.sending) > 60_000) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, { capture: true });
    // GET-форма (фильтры, поиск) из открытой шторки: запись шторки снимается из истории
    // до отправки, иначе «назад» после фильтра вернёт адрес без содержимого.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        const dialog = form.closest?.('dialog[open]');
        if (!dialog?.matches(':modal') || (form.method || 'get').toLowerCase() !== 'get') return;
        event.preventDefault();
        event.stopPropagation();
        const submitter = event.submitter;
        closeSheet(dialog).then(() => form.requestSubmit(submitter ?? undefined));
    }, true);
    document.addEventListener('turbo:submit-end', (event) => event.detail.formSubmission.submitter?.removeAttribute('aria-busy'));

    // POST из шторки: ответ — редирект на тот же адрес, Turbo делает morph, а
    // open у диалога морф бережёт — шторка оставалась висеть. Успешная отправка
    // закрывает её, кроме случая, когда сервер снова просит её открыть (ошибки формы).
    let submittedSheet = null;
    document.addEventListener('turbo:submit-end', (event) => {
        const form = event.target;
        const dialog = form.closest?.('dialog[open]');
        // Ответ потоком закрывает свою шторку сам (`sheet-done`): иначе первая же отрисовка потом закрыла бы чужую открытую.
        if (event.detail.fetchResponse?.contentType?.startsWith('text/vnd.turbo-stream')) return;
        if (event.detail.success && dialog?.matches(':modal') && (form.method || 'get').toLowerCase() !== 'get') submittedSheet = dialog;
    });
    document.addEventListener('turbo:before-render', (event) => {
        const dialog = submittedSheet;
        submittedSheet = null;
        if (!dialog?.open) return;
        const fresh = dialog.id ? event.detail.newBody?.querySelector(`#${CSS.escape(dialog.id)}`) : null;
        if (fresh?.dataset.sheetOpenValue !== 'true') closeSheet(dialog);
    });
}

// Android: долгое нажатие по фото и хрому не открывает меню Chrome «Открыть в новой вкладке».
export function calmLongPress() {
    document.addEventListener('contextmenu', (event) => {
        if (event.target.closest('.tabbar, .header, .action-bar, .photo-strip, .pack-strip, [data-gallery-target="strip"]')) event.preventDefault();
    });
}

// Тактильный отклик: настоящее касание по невидимому switch (.haptic) в табе и
// закладке даёт тик на iPhone; его клик наружу не идёт, а change становится
// кликом по хозяину — таб-бар и Turbo видят обычный тап. Android — короткая вибрация.
// Чипы (.choice) и галочки — сами switch, им ничего пробрасывать не надо.
export function haptics() {
    document.addEventListener('click', (event) => {
        if (event.target.matches?.('input.haptic')) event.stopPropagation();
    }, true);
    document.addEventListener('change', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('switch')) return;
        if (!/iphone|ipad/i.test(navigator.userAgent)) navigator.vibrate?.(8);
        if (!input.classList.contains('haptic')) return;
        event.stopPropagation();
        input.checked = false;
        // Фокус на невидимой галке не держим (Chromium и Android ставят его нажатием, а таб-бар постоянный — фокус переживал
        // переход): «человек в поле ввода» — и живое обновление страницы ждало следующего касания (`live.js` busy).
        input.blur();
        const host = input.parentElement;
        host?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, view: window }));
    }, true);
}
