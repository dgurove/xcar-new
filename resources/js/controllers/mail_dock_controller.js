import { Controller } from '@hotwired/stimulus';

// Плашка действий письма снизу окна (`x-mail.dock`, 16.12.2026, как Mail iOS 26): действует на раскрытое письмо своей цепочки.
// Ссылки «Ответить» и «Переслать» и «⋯» живут в самом письме (`.letter-acts`, скрыты) — плашка нажимает их, «⋯» открывает меню
// письма от своей кнопки (`sheet#open` с якорем — кнопкой плашки). Раскрытого письма с действиями нет — плашки нет. Цепочке
// короче окна плашка всё равно стоит у его низа: цепочке ставится наименьшая высота до низа прокрутки (`--chain-fill`).
export default class extends Controller {
    static targets = ['archive'];

    connect() {
        this.chain = this.element.closest('.chain');
        if (!this.chain) return;
        this.sync = () => this.update();
        this.chain.addEventListener('toggle', this.sync, true);
        this.chain.addEventListener('turbo:frame-load', this.sync);
        this.observer = new MutationObserver(this.sync);
        this.observer.observe(this.chain, { subtree: true, attributes: true, attributeFilter: ['open'] });
        this.onResize = () => this.fill();
        addEventListener('resize', this.onResize);
        this.update();
        requestAnimationFrame(() => this.fill());
    }

    disconnect() {
        this.chain?.removeEventListener('toggle', this.sync, true);
        this.chain?.removeEventListener('turbo:frame-load', this.sync);
        this.observer?.disconnect();
        removeEventListener('resize', this.onResize);
    }

    // Раскрытое письмо этой цепочки, у которого есть действия; раскрыто несколько (разбор) — нижнее из видимых в окне. Раскрыта
    // часть без своих действий («Ещё файлы к письму») — самое новое письмо с действиями (его плашка раскроет).
    get current() {
        const acting = [...this.chain.querySelectorAll('details.letter-body')].filter((d) => d.querySelector(':scope > .letter-acts'));
        const open = acting.filter((d) => d.open);
        if (open.length < 2) return open[0] ?? acting[0] ?? null;
        const bottom = this.element.getBoundingClientRect().top;
        return open.filter((d) => d.getBoundingClientRect().top < bottom).at(-1) ?? open[0];
    }

    // Действие на свёрнутое письмо — сперва раскрыть его (ответ встаёт под его текстом).
    opened() {
        const d = this.current;
        if (d && !d.open) d.querySelector(':scope > summary')?.click();
        return d;
    }

    update() {
        const d = this.current;
        // Под письмом открыт ответ — плашки нет, как в Mail iOS: она ложилась на «Отправить» (24.12.2026). «Отмена» её вернёт.
        this.element.hidden = !d || !!d.querySelector('turbo-frame[id^="reply-pane-"] form');
        if (!d || !this.hasArchiveTarget) return;
        // «В архив» — форма письма вне меню; ветка уже в архиве — «Вернуть из архива». Формы нет — кнопки нет.
        const form = d.querySelector(':scope > .letter-acts form[data-mail-act="archive"]');
        const back = form?.hasAttribute('data-archived');
        this.archiveTarget.hidden = !form;
        this.archiveTarget.classList.toggle('is-archived', !!back);
        const label = back ? 'Вернуть из архива' : 'В архив';
        this.archiveTarget.setAttribute('aria-label', label);
        this.archiveTarget.title = label;
    }

    // Наименьшая высота цепочки — до низа ближайшей прокрутки: плашка липнет к низу окна, а не висит под коротким письмом.
    fill() {
        const scroller = this.scroller();
        if (!scroller) return;
        const top = this.chain.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop;
        const pad = parseFloat(getComputedStyle(scroller).paddingBottom) || 0;
        this.chain.style.setProperty('--chain-fill', `${Math.max(0, scroller.clientHeight - top - pad)}px`);
    }

    scroller() {
        for (let el = this.chain.parentElement; el; el = el.parentElement) {
            const o = getComputedStyle(el).overflowY;
            if ((o === 'auto' || o === 'scroll') && el.scrollHeight >= el.clientHeight) return el;
        }
        return document.getElementById('scroller');
    }

    press(kind) {
        const link = this.opened()?.querySelector(`:scope > .letter-acts [data-mail-act="${kind}"]`);
        if (!link) return;
        const frame = document.getElementById(link.dataset.turboFrame);
        // Ответ открывается под письмом — к нему и прокрутить, когда встанет.
        frame?.addEventListener('turbo:frame-load', () => frame.scrollIntoView({ block: 'start', behavior: 'smooth' }), { once: true });
        link.click();
    }

    reply() { this.press('reply'); }

    archive() {
        this.current?.querySelector(':scope > .letter-acts form[data-mail-act="archive"]')?.requestSubmit();
    }

    forward() { this.press('forward'); }

    more(event) {
        const host = this.current?.querySelector(':scope > .letter-acts [data-controller~="sheet"]');
        const sheet = host && this.application.getControllerForElementAndIdentifier(host, 'sheet');
        sheet?.open({ currentTarget: event.currentTarget, detail: event.detail });
    }
}
