import { Controller } from '@hotwired/stimulus';

// Кнопка в поле вписывает готовое значение («б/н» в номер убытка) так, будто его набрали: форма видит правку. Чип
// подсказки суммы (`data-put-scope` у формы, `keep` — чип остаётся) — так же, в первое поле формы, а с `name` — в поле с этим
// именем («Цены» машины, что вернулась из «Без подтверждений»: первое поле там закупочная).
export default class extends Controller {
    set(event) {
        const scope = this.element.closest('[data-put-scope]') ?? this.element.closest('.vin-box');
        const name = event.params.name;
        const input = scope?.querySelector(name ? `input[name="${CSS.escape(name)}"]` : 'input:not([type=hidden])');
        if (!input) return;
        input.value = event.params.value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        if (!event.params.keep) this.element.hidden = true;
    }
}
