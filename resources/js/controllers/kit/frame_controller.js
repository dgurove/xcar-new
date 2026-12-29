import { Controller } from '@hotwired/stimulus';
import { darken, restore } from '../../lib/mail-dark';
import { contactLinks } from '../../tel';

// Письмо в песочнице iframe: высота по содержимому. Письмо в закрытой шторке грузится невидимым
// (высота нулевая) — подгоняется заново, когда рамка получает ширину. Простое письмо рисуется цветами темы
// (BodyRenderer): класс dark / light у письма — тот же, что у приложения, и при смене темы на лету; свёрстанное в тёмной
// теме перекрашивает `lib/mail-dark.js`.
export default class extends Controller {
    static targets = ['frame'];

    connect() {
        if (this.frameTarget.contentDocument?.readyState === 'complete') this.fit();
        this.width = this.frameTarget.clientWidth;
        this.observer = new ResizeObserver(() => {
            const width = this.frameTarget.clientWidth;
            if (width > 0 && width !== this.width) { this.width = width; this.fit(); }
        });
        this.observer.observe(this.frameTarget);
        this.theme = new MutationObserver(() => this.paint());
        this.theme.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    }

    disconnect() {
        this.observer?.disconnect();
        this.bodyObserver?.disconnect();
        this.theme?.disconnect();
    }

    paint() {
        try {
            const root = this.frameTarget.contentDocument?.documentElement;
            const dark = document.documentElement.classList.contains('dark');
            root?.classList.toggle('dark', dark);
            root?.classList.toggle('light', !dark);
            // Свёрстанное письмо — своими цветами: в тёмной теме перекрашивается (`lib/mail-dark.js`), в светлой — как было.
            if (root?.hasAttribute('data-styled')) {
                if (dark) darken(root.ownerDocument, this.frameTarget); else restore(root.ownerDocument);
            }
        } catch {}
    }

    fit() {
        this.paint();
        try {
            const doc = this.frameTarget.contentDocument;
            // Телефон и почта в письме — то же окошко «Скопировать / Позвонить | Написать», что везде (`tel.js`), а не звонок и
            // почтовый клиент сразу (07.12.2026).
            contactLinks(doc);
            // «› Подпись» в письме раскрыли или свернули — высота заново. Не по `toggle`: в песочнице без скриптов Safari событий
            // письма родителю не отдаёт, подпись раскрывалась за краем рамки (23.11.2026, начальник: «жму — кнопка не работает»).
            // Размер тела письма видит наблюдатель родителя — он и подгоняет рамку.
            if (doc?.body && this.body !== doc.body) {
                this.body = doc.body;
                this.bodyObserver?.disconnect();
                this.bodyObserver = new ResizeObserver(() => this.size(doc));
                this.bodyObserver.observe(doc.body);
            }
            this.size(doc);
        } catch {
            this.frameTarget.style.height = '480px';
        }
    }

    // Высота — по низу содержимого, а не по документу: документ не ниже самой рамки, и короткое письмо («Отлично! Спасибо!»)
    // оставляло под собой пустоту до прежних 60 px (17.11.2026, в цепочке писем это дыра между письмами).
    size(doc) {
        const body = doc?.body;
        if (!body) return;
        const margin = (el) => parseFloat(getComputedStyle(el).marginBottom) || 0;
        let bottom = body.getBoundingClientRect().bottom + margin(body);
        for (const el of body.children) {
            const r = el.getBoundingClientRect();
            if (r.height > 0) bottom = Math.max(bottom, r.bottom + margin(el));
        }
        const height = Math.ceil(bottom + (doc.defaultView?.scrollY || 0));
        if (height > 0) this.frameTarget.style.height = Math.min(Math.max(height, 20), 4000) + 'px';
    }
}
