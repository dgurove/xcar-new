import { Controller } from '@hotwired/stimulus';
import { closeSheet } from '../../sheet';
import { confirmSheet } from '../../confirm';

// «Отказ от сделки…» (03.12.2026, `x-offer.refuse-sheet`, `RefuseDeal`). Причина, комментарий и сообщение менеджеру — поля этой
// шторки, а отдают машину шторкой «Отдать» (своя форма: цена, схема, вывоз) и отказываются от неё окном письма. Поэтому:
// - `carry` — перед открытием шторки «Отдать» кладёт поля скрытыми `refuse[…]` прямо в её формы (`GiveController` пишет причину
//   прежней сделке); закрыли шторку не отдав — убираются, перерисовали страницу — уходят вместе со старой шторкой. Сервер вернул
//   ошибку — шторка открывается заново с `<template data-refuse-old>` (old()), причина снова уходит с формой;
//   Сегмент «В резерв | Отклонить» прежнего подтверждения (`x-offer.give-previous`) при этом спрятан: отказавшегося в резерв не ставим;
// - `drop` — «Отказаться…» (11.12.2026, владелец: «часто письмо писать и не нужно»): «Вы уверены?» с выбором, обе кнопки красные
//   (владелец: «а то ощущение, что вторая — не отказ, а просто написать»): «Отказаться и написать поставщику…» — `mail`,
//   «Отказаться без письма» — форма с `next=drop` (машина в архив);
// - `mail` — окно письма «не актуально» с причиной в адресе (`MailController::compose` → `refuse_drop`);
// - `resale` — «Вернуть в продажу» раскрывает часы под строкой.
const FIELDS = ['why', 'note', 'say'];

function inject(form, values) {
    form.querySelectorAll('input[data-refuse-carried]').forEach((i) => i.remove());
    for (const key of FIELDS) {
        if (!values[key]) continue;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = `refuse[${key}]`;
        input.value = values[key];
        input.dataset.refuseCarried = '';
        form.append(input);
    }
}

// Шторка «Отдать» вернулась с ошибкой (`give-sheet`: old()) — причина с её формой снова (захват до Turbo: он собирает данные на `submit`).
window.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.querySelector('input[data-refuse-carried]')) return;
    const old = form.closest('dialog')?.querySelector('template[data-refuse-old]');
    if (old) inject(form, old.dataset);
}, true);

export default class extends Controller {
    static targets = ['form', 'resale', 'resaleRow'];

    values() {
        const out = {};
        for (const key of FIELDS) out[key] = (this.formTarget.elements.namedItem(`refuse[${key}]`)?.value || '').trim();
        return out;
    }

    carry(event) {
        const id = (event.currentTarget.dataset.emitEventParam || '').replace(/:open$/, '');
        const dialog = id && document.getElementById(id);
        if (!(dialog instanceof HTMLDialogElement)) return;
        const values = this.values();
        const previous = (hidden) => dialog.querySelectorAll('[data-give-previous]').forEach((el) => { el.hidden = hidden; });
        dialog.querySelectorAll('form').forEach((form) => inject(form, values));
        previous(true);
        // Закрыли, не отдав, — причина больше ни к чему. Отправка закрывает шторку после ответа: данные формы уже собраны.
        dialog.addEventListener('close', () => setTimeout(() => {
            dialog.querySelectorAll('input[data-refuse-carried]').forEach((i) => i.remove());
            previous(false);
        }, 0), { once: true });
    }

    async drop(event) {
        const { url, text } = event.params;
        const answer = await confirmSheet('Вы уверены?', { text, label: 'Отказаться и написать поставщику…', danger: true, cancel: 'Отмена', alt: { label: 'Отказаться без письма', strong: true } });
        if (answer === 'ok') return this.mail({ params: { url } });
        if (answer !== 'alt') return;
        // `next=drop` — кнопкой-отправителем, а не скрытым полем: поле оставалось в форме, и после сбоя отправки «Вернуть в
        // продажу» той же шторки уходило с ним (последнее `next` побеждает) — машина в архив вместо продажи. Turbo собирает данные
        // на `submit` сразу, поэтому кнопку можно убрать тут же.
        const form = this.formTarget;
        const button = document.createElement('button');
        button.type = 'submit';
        button.name = 'next';
        button.value = 'drop';
        button.hidden = true;
        form.append(button);
        try { form.requestSubmit(button); } finally { button.remove(); }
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
