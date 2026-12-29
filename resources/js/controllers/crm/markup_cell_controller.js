import { Controller } from '@hotwired/stimulus';
import { floorFrom } from '../../lib/floor';
import { nums, rub, rubles } from '../../lib/money';

// Окно надбавки варианта B2B (01.12.2026, `admin/b2b/show`): «Плюс | Минус», «Рубли | Проценты | Оба» показывает свои поля, при «Оба» —
// «Что меньше | Что больше»; строка «При 1 000 000 ₽» — что получит страховая при такой оценке (`lib/floor.js`, как сервер). С 04.12.2026
// в окне и границы диапазона «От» / «До»: пример — оценка внутри вписанных границ той же формулой, что `$sample` в `admin/b2b/show`.

export default class extends Controller {
    static targets = ['rub', 'pct', 'pick', 'result', 'sample', 'from', 'to'];
    static values = { sample: Number };

    connect() {
        this.sync();
        // Ошибка проверки (границы не растут) — POST → redirect на ту же страницу морфом: контроллер не переподключается, а поля
        // и строка «При …» пришли с сервера заново — показать и посчитать ещё раз.
        this.onMorph = () => this.sync();
        document.addEventListener('turbo:morph', this.onMorph);
    }

    disconnect() {
        document.removeEventListener('turbo:morph', this.onMorph);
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
        const sample = this.sample();
        if (this.hasSampleTarget) this.sampleTarget.textContent = nums(sample);
        this.resultTarget.textContent = rub(floorFrom(sample, [[null, sign * add, sign * pct, pick]]));
    }

    // Оценка внутри границ: середина, до первой — 0,8 «до», после последней — полтора «от»; круглая до 10 000.
    sample() {
        if (!this.hasFromTarget && !this.hasToTarget) return this.sampleValue;
        const from = this.hasFromTarget ? (rubles(this.fromTarget.value) ?? 0) : 0;
        const to = this.hasToTarget ? (rubles(this.toTarget.value) ?? 0) : 0;
        const v = to ? (from ? (from + to) / 2 : to * 0.8) : (from ? from * 1.5 : this.sampleValue);
        return v > 0 ? Math.round(v / 10_000) * 10_000 : this.sampleValue;
    }
}
