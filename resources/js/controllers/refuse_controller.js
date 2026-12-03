import { Controller } from '@hotwired/stimulus';
import { closeSheet } from '../sheet';

// «Отказ от сделки…» (03.12.2026, `x-offer.refuse-sheet`, `RefuseDeal`). Причина, комментарий и сообщение менеджеру — поля этой
// шторки, а отдают машину шторкой «Отдать» (своя форма: цена, схема, вывоз) и отказываются от неё окном письма. Поэтому:
// - `carry` — перед открытием шторки «Отдать» запоминает поля; её форма при отправке получает их скрытыми `refuse[…]`
//   (`GiveController` пишет причину прежней сделке). Закрыли шторку не отправив, ушли со страницы или прошло 15 минут — забыто;
// - `mail` — окно письма «не актуально» с причиной в адресе (`MailController::compose` → `refuse_drop`);
// - `resale` — «Вернуть в продажу» раскрывает часы под строкой.
let pending = null;
const FIELDS = ['why', 'note', 'say'];
const TTL = 15 * 60 * 1000;

function live() {
    if (pending && Date.now() - pending.at > TTL) pending = null;
    return pending;
}

// Форма шторки «Отдать», открытой из отказа, — с причиной (захват до Turbo: он собирает данные формы на `submit`).
window.addEventListener('submit', (event) => {
    const p = live();
    const form = event.target;
    if (!p || !(form instanceof HTMLFormElement) || form.closest('dialog')?.id !== p.dialog) return;
    form.querySelectorAll('input[data-refuse-carried]').forEach((i) => i.remove());
    for (const key of FIELDS) {
        if (!p.values[key]) continue;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = `refuse[${key}]`;
        input.value = p.values[key];
        input.dataset.refuseCarried = '';
        form.append(input);
    }
}, true);

// Закрыли шторку «Отдать», не отдав, — причина больше ни к чему (`close` не всплывает — ловим на захвате).
window.addEventListener('close', (event) => {
    if (pending && event.target instanceof HTMLDialogElement && event.target.id === pending.dialog) {
        const id = pending.dialog;
        // Отправка закрывает шторку после ответа — данные формы уже собраны.
        setTimeout(() => { if (pending?.dialog === id) pending = null; }, 0);
    }
}, true);
document.addEventListener('turbo:visit', () => { pending = null; });

export default class extends Controller {
    static targets = ['form', 'resale', 'resaleRow'];

    values() {
        const out = {};
        for (const key of FIELDS) out[key] = (this.formTarget.elements.namedItem(`refuse[${key}]`)?.value || '').trim();
        return out;
    }

    carry(event) {
        const name = event.currentTarget.dataset.emitEventParam || '';
        pending = { dialog: name.replace(/:open$/, ''), values: this.values(), at: Date.now() };
    }

    async mail(event) {
        const url = new URL(event.params.url, location.origin);
        const values = this.values();
        for (const key of FIELDS) if (values[key]) url.searchParams.set(key, values[key]);
        const dialog = this.element.querySelector('dialog[open]');
        if (dialog) await closeSheet(dialog);
        window.dispatchEvent(new CustomEvent('letters:open', { detail: { url: url.pathname + url.search } }));
    }

    resale() {
        const open = this.resaleTarget.hidden;
        this.resaleTarget.hidden = !open;
        this.resaleRowTarget.setAttribute('aria-expanded', String(open));
    }
}
