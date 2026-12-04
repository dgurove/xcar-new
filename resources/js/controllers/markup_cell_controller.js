import { Controller } from '@hotwired/stimulus';
import { floorFrom } from '../lib/floor';
import { rub, rubles } from '../lib/money';

// Окно надбавки варианта B2B (01.12.2026, `admin/b2b/show`): «Плюс | Минус», «Рубли | Проценты | Оба» показывает свои поля, при «Оба» —
// «Что меньше | Что больше»; строка «При 1 000 000 ₽» — что получит страховая при такой оценке (`lib/floor.js`, как сервер).

export default class extends Controller {
    static targets = ['rub', 'pct', 'pick', 'result'];
    static values = { sample: Number };

    connect() {
        this.sync();
    }

    sync() {
        const kind = this.element.querySelector('input[name=kind]:checked')?.value ?? 'rub';
        this.rubTarget.hidden = kind === 'pct';
        this.pctTarget.hidden = kind === 'rub';
        this.pickTarget.hidden = kind !== 'both';
        // `contents` у обёрток: прятать сами поля.
        this.rubTarget.querySelectorAll('.field').forEach((f) => { f.hidden = kind === 'pct'; });
        this.pctTarget.querySelectorAll('.field').forEach((f) => { f.hidden = kind === 'rub'; });
        const add = kind === 'pct' ? 0 : (rubles(this.rubTarget.querySelector('input')?.value ?? '') ?? 0);
        const pct = kind === 'rub' ? 0 : (Number(String(this.pctTarget.querySelector('input')?.value ?? '').replace(',', '.').replace(/[^\d.]/g, '')) || 0);
        const pick = kind === 'both' ? (this.element.querySelector('input[name=pick]:checked')?.value ?? 'min') : undefined;
        // «Минус» — скидка к оценочной («Отказные», 04.12.2026).
        const sign = this.element.querySelector('input[name=sign]:checked')?.value === 'minus' ? -1 : 1;
        this.resultTarget.textContent = rub(floorFrom(this.sampleValue, [[null, sign * add, sign * pct, pick]]));
    }
}
