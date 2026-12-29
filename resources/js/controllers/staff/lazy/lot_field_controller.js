import { Controller } from '@hotwired/stimulus';
import { csrf, request } from '../../../lib/http';

// Мигторг в поле номера убытка (x-offer.migtorg-field): вписали номер — сразу кружок, через полсекунды сервер отвечает
// значком по этому номеру (`/offers/{n}/migtorg?ref=`): лот нашёлся — горит знак Мигторга. Нажали знак — «Это она»:
// сама форма предложения уходит с `then=migtorg` — номер и все несохранённые правки (вендор, цены) сохраняются,
// данные и фото начинают заполняться. Пока качается — значок переспрашивается раз в три секунды.
export default class extends Controller {
    static targets = ['wait'];
    static values = { url: String, take: String, running: Boolean };

    connect() {
        this.field = this.element.closest('.vin-box')?.querySelector('input');
        this.onInput = () => {
            clearTimeout(this.timer);
            this.waiting(this.field.value.trim() !== '');
            this.timer = setTimeout(() => this.check(), 500);
        };
        this.field?.addEventListener('input', this.onInput);
        this.last = this.field?.value.trim();
        if (this.runningValue) this.poll = setTimeout(() => this.check(true), 3000);
    }

    disconnect() {
        clearTimeout(this.timer);
        clearTimeout(this.poll);
        this.abort?.abort();
        this.field?.removeEventListener('input', this.onInput);
    }

    // Кружок поиска — вместо значка, пока ответ не пришёл.
    waiting(on) {
        this.element.querySelectorAll(':scope > :not([data-lot-field-target])').forEach((el) => { el.hidden = on; });
        this.waitTarget.hidden = !on;
    }

    async check(force = false) {
        const ref = this.field?.value.trim() ?? '';
        if (!force && ref === this.last) { this.waiting(false); return; }
        this.last = ref;
        if (ref === '') { this.waiting(false); this.element.querySelectorAll(':scope > :not([data-lot-field-target])').forEach((el) => el.remove()); return; }
        this.abort?.abort();
        this.abort = new AbortController();
        // Значок в фоне: не ответил (или ответ устарел) — кружок гаснет, тоста нет.
        const res = await request(`${this.urlValue}?ref=${encodeURIComponent(ref)}`, { signal: this.abort.signal, accept: 'text/html', quiet: true });
        if (res) this.element.outerHTML = await res.text();
        else this.waiting(false);
    }

    // Знак нажали: своя форма рядом (поле — внутри формы предложения, вложить форму нельзя); в карточке строки —
    // внутри её фрейма, ответ рисуется там же.
    take() {
        const own = this.field?.form;
        const bar = own && this.application.getControllerForElementAndIdentifier(own, 'save-bar');
        if (bar) {
            // Только тронутые поля и номер (`_fields[]`): пустая марка черновика не валит проверку, а выбранный и не
            // сохранённый вендор не теряется — 04.10.2026 знак слал один номер, и «Т‑Страхование» возвращалось в «Совком».
            own.querySelectorAll('[data-lot-field-extra]').forEach((i) => i.remove());
            bar.dirty.add(this.field.name);
            bar.touched = true;
            const put = (name, value) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; i.dataset.lotFieldExtra = ''; own.append(i); };
            if (!bar.partialValue) bar.dirty.forEach((name) => put('_fields[]', name));
            put('then', 'migtorg');
            this.waiting(true);
            own.requestSubmit();
            return;
        }
        const form = document.createElement('form');
        form.method = 'post';
        form.action = this.takeValue;
        form.hidden = true;
        const add = (name, value) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; form.append(i); };
        add('_token', csrf());
        add('act', 'take');
        add('ref', this.field?.value.trim() ?? '');
        const frame = this.element.closest('turbo-frame');
        if (frame) form.dataset.turboFrame = frame.id;
        (frame ?? document.body).append(form);
        this.waiting(true);
        form.requestSubmit();
    }
}
