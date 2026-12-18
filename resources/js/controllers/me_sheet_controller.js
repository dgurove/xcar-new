import { Controller } from '@hotwired/stimulus';

// Шторка кабинета по аватару в шапке телефона (`x-ui.me-sheet`, 18.12.2026, как «Учётная запись» в App Store). Пункт шторки
// уводит на свой экран обычным переходом; «‹» оттуда — шаг истории назад на страницу под шторкой, и шторка открывается
// снова. Какая страница была под шторкой — в sessionStorage; пока ходят по экранам кабинета (аватар горит), она держится,
// ушли в раздел — забыта. Фрейм повторного открытия перечитывается: бейджи пунктов не стареют.
const KEY = 'me-sheet:under';
let restoring = false;
document.addEventListener('turbo:visit', (e) => { restoring = e.detail.action === 'restore'; });
document.addEventListener('turbo:load', () => { setTimeout(() => { restoring = false; }); });

const read = () => { try { return sessionStorage.getItem(KEY); } catch { return null; } };
const write = (v) => { try { if (v) sessionStorage.setItem(KEY, v); else sessionStorage.removeItem(KEY); } catch {} };

export default class extends Controller {
    static targets = ['button', 'frame'];

    connect() {
        const under = read();
        if (!under) return;
        if (restoring && under === location.href) {
            write(null);
            // Открыть после того, как Turbo дорисовал восстановленную страницу и вернул прокрутку.
            requestAnimationFrame(() => requestAnimationFrame(() => { if (this.element.isConnected) this.buttonTarget.click(); }));
            return;
        }
        if (!this.buttonTarget.hasAttribute('aria-current')) write(null);
    }

    opened() {
        const frame = this.frameTarget;
        if (frame.hasAttribute('complete')) frame.reload();
    }

    // Переход по пункту шторки — запомнить страницу под ней. Ссылки в новую вкладку и мимо Turbo — не наш случай.
    leave(event) {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || link.target === '_blank' || link.dataset.turbo === 'false' || link.origin !== location.origin) return;
        write(location.href);
    }
}
