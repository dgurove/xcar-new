import { Controller } from '@hotwired/stimulus';
import { openSheet, closeSheet } from '../../sheet';
import { browserName, confirm, fixSteps, needsHomeScreen, subscribe, subscription, supported, test } from '../../lib/push';
import { pushLost } from '../../push-sync';

// Окно «Уведомления на это устройство» (x-push.offer): предложение → разрешение → пробное и «Видите его?» → готово.
// Само открывается на главном списке приложения, когда на устройстве пушей нет: не раньше шторки Telegram (она первая
// на том же экране), не чаще раза в неделю и не больше трёх раз — память устройства, пуш у каждого устройства свой.
const WEEK = 7 * 24 * 3600 * 1000;
const DAY = 24 * 3600 * 1000;

export default class extends Controller {
    static targets = ['step', 'scene', 'fixSteps', 'browser', 'siteSteps', 'blockedTitle'];
    static values = { intro: Array, user: String };

    connect() {
        this.onOpen = () => this.open();
        window.addEventListener('push:open', this.onOpen);
        this.onLoad = () => this.intro();
        document.addEventListener('turbo:load', this.onLoad);
        this.intro();
    }

    disconnect() {
        clearTimeout(this.timer);
        window.removeEventListener('push:open', this.onOpen);
        document.removeEventListener('turbo:load', this.onLoad);
    }

    get key() { return `push:offer:${this.userValue}`; }

    memory() {
        try { return JSON.parse(localStorage.getItem(this.key)) || { n: 0, at: 0 }; } catch { return { n: 3, at: Date.now() }; }
    }

    // Пуши потеряны (`push-lost`, 30.11.2026: у Макарова подписка истекла, а окно молчало — разрешение «запрещено» выходило
    // сразу, а три показа за всё время кончились ещё до этого) — окно раз в сутки без лимита, при запрете — сразу как разрешить.
    // Ссылка `?push=1` (сообщение «Пуши отключились») открывает его на любой странице.
    async intro() {
        clearTimeout(this.timer);
        const url = new URL(location.href);
        const asked = url.searchParams.get('push') === '1';
        if (asked) { url.searchParams.delete('push'); history.replaceState(history.state, '', url); }
        if (!asked && !this.introValue.includes(location.pathname)) return;
        if (!supported() && !needsHomeScreen()) return;
        const lost = pushLost();
        const permission = 'Notification' in window ? Notification.permission : 'default';
        // Потеряны, а разрешение есть — подпишет заново `keepPush`, окно не нужно.
        if (lost && !asked && permission === 'granted') return;
        if (permission === 'denied' && !lost && !asked) return;
        const { n, at } = this.memory();
        if (!asked && (lost ? Date.now() - at < DAY : (n >= 3 || Date.now() - at < WEEK))) return;
        if (!lost && !asked && await subscription()) return;
        // Шторка Telegram открывается на том же экране через 1,5 с — пусть будет одна: она открылась — в этот раз молчим.
        this.timer = setTimeout(() => {
            if (document.querySelector('dialog:modal')) return;
            try { localStorage.setItem(this.key, JSON.stringify({ n: n + 1, at: Date.now() })); } catch {}
            this.open(permission === 'denied');
        }, asked ? 300 : 2600);
    }

    open(denied = false) {
        clearTimeout(this.timer);
        const dialog = this.element.querySelector('dialog');
        if (!dialog || dialog.open) return;
        this.show(needsHomeScreen() ? 'ios' : 'offer');
        if (denied === true && !needsHomeScreen()) {
            this.blockedTitleTarget.textContent = 'Уведомления запрещены для сайта';
            this.fill(this.siteStepsTarget, siteSteps('denied'));
            this.show('blocked');
        }
        openSheet(dialog);
        this.play();
    }

    // Уведомление выезжает сверху заново при каждом открытии.
    play() {
        if (!this.hasSceneTarget) return;
        this.sceneTarget.classList.remove('is-playing');
        void this.sceneTarget.offsetWidth;
        this.sceneTarget.classList.add('is-playing');
    }

    show(name) {
        this.stepTargets.forEach((step) => { step.hidden = step.dataset.step !== name; });
    }

    async enable() {
        if (needsHomeScreen()) { this.show('ios'); return; }
        if (Notification.permission === 'default') this.show('prompt');
        const { state, sub } = await subscribe();
        if (state === 'granted') { this.sub = sub; this.again(); return; }
        if (state === 'failed') { this.show('offer'); window.toast?.('Не получилось включить уведомления', 'danger'); return; }
        // 'default' — Chrome не показал окно, а спрятал запрос в значок адресной строки; 'denied' — запрещено для сайта.
        this.blockedTitleTarget.textContent = state === 'default' ? 'Браузер спрятал запрос' : 'Уведомления запрещены для сайта';
        this.fill(this.siteStepsTarget, siteSteps(state));
        this.show('blocked');
    }

    async again() {
        this.show('test');
        if (!(await test(this.sub))) { this.show('offer'); window.toast?.('Не получилось отправить пробное', 'danger'); }
    }

    async yes() {
        this.show('done');
        navigator.vibrate?.(20);
        confirm(this.sub, true);
        document.dispatchEvent(new CustomEvent('push:subscribed'));
    }

    no() {
        this.browserTarget.textContent = `${browserName()} получил его, но система не показала. Разрешить можно в настройках`;
        this.fill(this.fixStepsTarget, fixSteps());
        this.show('fix');
        confirm(this.sub, false);
        document.dispatchEvent(new CustomEvent('push:subscribed'));
    }

    later() {
        closeSheet(this.element.querySelector('dialog'));
    }

    fill(list, steps) {
        list.replaceChildren(...steps.map((s) => Object.assign(document.createElement('li'), { textContent: s })));
    }
}

// Как разрешить уведомления самому сайту: на ПК — значок слева от адреса, на Android — меню браузера.
function siteSteps(state) {
    const agent = navigator.userAgent;
    if (/Android/.test(agent)) return ['Открыть меню браузера ⋮ и «Настройки»', 'Выбрать «Настройки сайтов», затем «Уведомления»', 'Разрешить для этого сайта и нажать «Попробовать снова»'];
    if (state === 'default') return ['Нажать колокольчик справа в адресной строке', 'Выбрать «Разрешить»', 'Нажать «Попробовать снова»'];
    return ['Нажать значок слева от адреса сайта', 'В «Уведомлениях» выбрать «Разрешить»', 'Обновить страницу и нажать «Попробовать снова»'];
}
