import { Controller } from '@hotwired/stimulus';

// Шторка «Интерес» одна на список галереи CRM (05.12.2026, владелец: лайк в строке, «по нажатию — менюшка с интересом»):
// лайк строки (`x-offer.gallery-row`, событие `interest-like:open` с номером и id машины) ставит форме адрес и машину и
// открывает шторку. Сама шторка — `x-offer.interest-for` без `offer`.
export default class extends Controller {
    open({ detail }) {
        const form = this.element.querySelector('form');
        if (!form || !detail?.number) return;
        form.action = `/offers/${detail.number}/interests`;
        const input = form.querySelector('input[name="interest_for"]');
        if (input) input.value = detail.offer ?? '';
        this.application.getControllerForElementAndIdentifier(this.element, 'sheet')?.open();
    }
}
