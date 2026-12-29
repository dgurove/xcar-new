import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { why } from '../../reload-guard';
import { onResume, RESUME } from '../../lib/resume';
import { whenConnected } from '../../lib/calm';

// Приложение на телефоне: воркер, бейдж на иконке, установка на экран «Домой».
export default class extends Controller {
    static targets = ['install'];

    connect() {
        this.register();
        this.badge();
        this.onLoad = () => this.badge();
        document.addEventListener('turbo:load', this.onLoad);
        document.addEventListener('badges:updated', this.onLoad);
        // Android: Chrome отдаёт событие один раз на полную загрузку, дальше живёт в window
        // (тело страницы Turbo меняет, контроллер подключается заново).
        if (!window.installListening) {
            window.installListening = true;
            window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); window.installPrompt = e; document.dispatchEvent(new CustomEvent('install:changed')); });
            window.addEventListener('appinstalled', () => { window.installPrompt = null; document.dispatchEvent(new CustomEvent('install:changed')); });
        }
        document.addEventListener('install:changed', this.onInstall = () => this.showInstall());
        this.showInstall();
    }

    disconnect() {
        document.removeEventListener('turbo:load', this.onLoad);
        document.removeEventListener('badges:updated', this.onLoad);
        document.removeEventListener('install:changed', this.onInstall);
    }

    // Скрипт воркера всегда из сети; в standalone полных загрузок нет, поэтому
    // обновление проверяется ещё и при возврате из фона.
    async register() {
        // Была петля перезагрузок (reload-guard) — до конца сеанса без воркера.
        if (!('serviceWorker' in navigator) || window.swRegistered || window.reloadStorm) return;
        // «Сбросить приложение» в профиле — сутки без воркера (`app_reset_controller`).
        try { if (Number(localStorage.getItem('sw:off')) > Date.now()) return; } catch {}
        window.swRegistered = true;
        try {
            // Сценарий воркера iPhone качает своим соединением — не в ту же секунду, что страницу и поток (`lib/calm.js`,
            // 22.12.2026). Воркера ещё нет — почти сразу: без него нет ни кэша, ни пушей.
            const later = navigator.serviceWorker.controller ? 10_000 : 1500;
            setTimeout(async () => {
                await whenConnected();
                const registration = await navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).catch(() => null);
                if (registration) onResume(() => setTimeout(() => registration.update().catch(() => {}), 10_000), RESUME.worker);
            }, later);
            // Тап по уведомлению (Android): воркер просит окно перейти — обычный визит.
            navigator.serviceWorker.addEventListener('message', (e) => e.data?.navigate && Turbo.visit(e.data.navigate));
            // Вышла новая версия, а окно открыто — воркер просит обновиться (sw.js, activate). Человек что-то делает
            // (открыта шторка, набрано в форме, поле в фокусе) — не под пальцем: следующий переход пойдёт полной
            // загрузкой. Не чаще раза в полминуты: две версии воркера подряд не должны гонять окно по кругу.
            navigator.serviceWorker.addEventListener('message', (e) => {
                if (!e.data?.reload) return;
                let last = 0;
                try { last = Number(sessionStorage.getItem('sw-reload-at')) || 0; } catch {}
                if (Date.now() - last < 30_000) return;
                const busy = document.querySelector('dialog:modal, form[data-dirty]') || document.activeElement?.matches?.('input, textarea, select, [contenteditable="true"]');
                const reload = (url) => {
                    try { sessionStorage.setItem('sw-reload-at', String(Date.now())); } catch {}
                    why('sw:reload');
                    if (url) location.href = url; else location.reload();
                };
                if (!busy) { reload(); return; }
                if (window.swPending) return;
                window.swPending = true;
                document.addEventListener('turbo:before-visit', (v) => { v.preventDefault(); reload(v.detail.url); }, { once: true });
            });
        } catch {}
    }

    // Число — уведомления и чаты вместе, из meta (её обновляет /live/badges вместе с бейджами).
    badge() {
        const count = Number(document.querySelector('meta[name="badge-count"]')?.content || 0);
        if (!('setAppBadge' in navigator)) return;
        (count > 0 ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(() => {});
    }

    get standalone() {
        return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone || document.cookie.includes('app=1');
    }

    get ios() {
        return /iphone|ipad/i.test(navigator.userAgent) && !window.MSStream;
    }

    // Кнопка «Установить приложение» в кабинете: на Android — когда Chrome готов, на iOS — всегда вне приложения.
    showInstall() {
        if (!this.hasInstallTarget) return;
        this.installTarget.hidden = this.standalone || !(window.installPrompt || this.ios);
    }

    async install() {
        if (window.installPrompt) {
            window.installPrompt.prompt();
            const { outcome } = await window.installPrompt.userChoice;
            if (outcome === 'accepted') window.installPrompt = null;
            this.showInstall();
            return;
        }
        this.hint();
    }

    // iOS: поставить можно только «Поделиться → На экран Домой» — подсказка по нажатию «Установить приложение». Сама, раз в
    // неделю, она больше не всплывает (02.12.2026, владелец: тост висел поверх окна push-подписки «Сначала на экран „Домой“»,
    // которое говорит то же самое, — «зачем она там вообще»).
    hint() {
        window.toast?.(`${document.querySelector('meta[name="apple-mobile-web-app-title"]')?.content ?? 'XCAR'} на экран «Домой»: Поделиться → На экран «Домой»`);
    }
}
