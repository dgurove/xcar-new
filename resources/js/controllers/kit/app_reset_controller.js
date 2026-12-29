import { Controller } from '@hotwired/stimulus';

// «Сбросить приложение» в профиле (07.12.2026, Сергей на парковке: «Нет связи» в Safari и в приложении, из Telegram — работает):
// снять service worker и его кэши, на сутки — без воркера (`pwa_controller` смотрит `sw:off`), вход и настройки остаются.
// Журнал обрывов (`net.js`, `net:failures`) пишет, был ли воркер: так видно, в нём ли дело. Запускается адресом
// `/account?reset-app=1` после «Вы уверены?» формы.
export default class extends Controller {
    static values = { now: Boolean };

    async connect() {
        if (!this.nowValue) return;
        try { localStorage.setItem('sw:off', String(Date.now() + 24 * 3600 * 1000)); } catch {}
        try { for (const r of (await navigator.serviceWorker?.getRegistrations?.()) ?? []) await r.unregister(); } catch {}
        try { for (const k of await caches.keys()) await caches.delete(k); } catch {}
        window.toast?.('Приложение сброшено');
        location.replace(location.pathname);
    }
}
