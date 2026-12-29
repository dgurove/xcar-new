import { Controller } from '@hotwired/stimulus';
import { nums, rosCar, rub, rubles } from '../../lib/money';
import { confirmSheet } from '../../confirm';

// Сколько на счёт за ТС, остальное — ссылкой (25.11.2026, `x-deal.invoice-split`): полоса остатка (цена − закупочная − вознаграждение −
// наличные) и два поля — счёт целиком и ссылкой; любое двигает другие. Цена, вознаграждение и наличные — поля той же формы: их
// правка не трогает вписанный счёт (ссылка забирает разницу, в минус не уходит: в форму идёт не больше цены минус вознаграждение и
// наличные, а вписанное помнится — цену стёрли и вписали заново, счёт тот же), а не вписанный идёт за умолчанием — Р.О.С. закупочная вверх до 50 000 (`rosCar`),
// ПРАЙМ всё в счёте. Меньше закупочной — как вписано: ошибку словами даёт сервер. У Совкомбанка ссылка из нуля спрашивает «Вы
// уверены?» по концу ввода (`change`), «Ещё подумаю» возвращает всё в счёт.
export default class extends Controller {
    static targets = ['bar', 'range', 'car', 'link', 'pct', 'hidden', 'rest', 'carText', 'linkText', 'carLabel'];
    static values = { cost: Number, sum: Number, top: Boolean, car: Number, ros: Boolean, step: { type: Number, default: 50000 }, set: Boolean, ask: String, title: String, ok: String, cancel: String, free: Boolean };

    // Без сделки (18.12.2026, шторка «Принять» / «Отдать», `x-offer.give-deal`): схема — отмеченная в той же форме (Р.О.С. — умолчание
    // вверх до 50 000, ПРАЙМ — всё в счёте, ДКП и «Напрямую» — шкалы нет), сумма — поле `amount`, если оно есть.
    get scheme() {
        return this.freeValue ? (this.form?.querySelector('input[type=radio][name="scheme"]:checked')?.value ?? null) : null;
    }

    get ros() {
        return this.freeValue ? this.scheme === 'ros' : this.rosValue;
    }

    connect() {
        this.form = this.element.closest('form');
        this.pinned = this.setValue;
        this.car = this.carValue;
        this.agreed = this.cap - this.effective > 0;
        this.onForm = (e) => { if (!this.element.contains(e.target)) this.follow(); };
        this.form?.addEventListener('input', this.onForm);
        this.form?.addEventListener('change', this.onForm);
        this.follow();
        // Что поля показали при открытии, — исходное, а не правка (20.12.2026: сервер рисует ползунок с 0, `follow` ставит его
        // на место, и нетронутое окно денег на закрытие спрашивало «Не сохранять?», `sheet.js` `dirty`).
        [this.rangeTarget, this.carTarget, this.linkTarget, ...(this.hasPctTarget ? [this.pctTarget] : [])].forEach((el) => { el.defaultValue = el.value; });
    }

    disconnect() {
        this.form?.removeEventListener('input', this.onForm);
        this.form?.removeEventListener('change', this.onForm);
    }

    // Сумма сделки, вознаграждение и наличные — из той же формы; поля суммы нет (окно денег сделки не правит её) — сумма сделки.
    // Вознаграждение сверху (тумблер `reward_in_sum` выключен, `x-deal.reward-side`) из суммы не вычитается.
    get cap() {
        const field = (name) => this.form?.querySelector(`[name="${name}"]:not([type=hidden])`) ?? this.form?.querySelector(`[name="${name}"]`);
        const v = (name) => rubles(field(name)?.value) ?? 0;
        const sumName = this.freeValue ? 'amount' : 'sum';
        const sum = field(sumName) ? v(sumName) : this.sumValue;
        const side = this.form?.querySelector('input[type=checkbox][name="reward_in_sum"]');
        const onTop = side ? !side.checked : this.topValue;
        return Math.max(0, sum - (onTop ? 0 : v('commission')) - v('cash_part'));
    }

    // Закупочная — полем той же шторки (25.11.2026), нет поля — какой была.
    get cost() {
        const field = this.form?.querySelector('[name="cost"]');
        return field ? (rubles(field.value) ?? this.costValue) : this.costValue;
    }

    get fallback() {
        return this.ros ? rosCar(this.cost, this.cap, this.stepValue) : this.cap;
    }

    // Что уходит в форму: вписанное (не больше цены минус вознаграждение и наличные) или умолчание. Вписанное больше предела
    // своими руками (`over`) уходит как есть — ошибку словами даёт поле и сервер (11.12.2026: «Счёт и договор» 1 600 000 при сумме
    // сделки 1 150 000 молча сохранялся 1 150 000, а поле показывало 1 600 000).
    get effective() {
        if (!this.pinned) return this.fallback;
        return this.over ? this.car : Math.min(this.cap, this.car);
    }

    // Другое поле формы (сумма сделки, вознаграждение, наличные): предел вырос до вписанного — ошибки нет; упал — ссылка забирает разницу.
    // Всё было в счёте (вписанное равно прежнему пределу) — счёт идёт за суммой сделки и дальше, ссылка из ничего не появляется.
    follow() {
        const cap = this.cap;
        if (this.pinned && !this.over && this.lastCap !== undefined && this.car === this.lastCap && cap > this.lastCap) this.car = cap;
        if (this.over && this.car <= cap) this.over = false;
        this.paint();
    }

    typedCar() {
        const car = rubles(this.carTarget.value);
        if (car === null) {
            this.pinned = false;
            this.over = false;
            return this.paint('car');
        }
        this.over = car > this.cap;
        this.pin(car, 'car');
    }

    typedLink() {
        this.over = false;
        this.pin(this.cap - (rubles(this.linkTarget.value) ?? 0), 'link');
    }

    // Доля ссылки от остатка (цена − закупочная − вознаграждение в сумме − наличные), целыми процентами.
    typedPct() {
        this.over = false;
        const typed = this.pctTarget.value.replace(/\D/g, '').slice(0, 3);
        if (typed !== this.pctTarget.value) this.pctTarget.value = typed;
        const p = Math.min(100, Number(typed || 0));
        const rest = Math.max(0, this.cap - this.cost);
        this.pin(this.cap - Math.round(rest * p / 100 / 1000) * 1000, 'pct');
    }

    slide() {
        this.over = false;
        const p = Number(this.rangeTarget.value);
        const rest = this.cap - this.cost;
        const car = p >= 100 ? this.cap : this.cost + Math.round(rest * p / 100 / 1000) * 1000;
        this.pin(Math.min(this.cap, car), 'range');
    }

    pin(car, from) {
        this.pinned = true;
        this.car = car;
        this.paint(from);
    }

    get sumNow() {
        const name = this.freeValue ? 'amount' : 'sum';
        const field = this.form?.querySelector(`[name="${name}"]:not([type=hidden])`) ?? this.form?.querySelector(`[name="${name}"]`);
        return field ? (rubles(field.value) ?? 0) : this.sumValue;
    }

    // Ошибка словами под полями (`field-error`, как с сервера); null — убрать.
    warn(text) {
        this.carTarget.closest('.field')?.classList.toggle('field-invalid', !!text);
        let note = this.element.querySelector(':scope > [data-invoice-split-error]');
        if (!text) {
            note?.remove();
            return;
        }
        this.element.querySelector(':scope > .field-error:not([data-invoice-split-error])')?.remove();
        if (!note) {
            note = document.createElement('p');
            note.className = 'field-error';
            note.dataset.invoiceSplitError = '';
            this.element.append(note);
        }
        note.textContent = text;
    }

    // Конец ввода: ссылка у Совкомбанка появилась — спросить.
    async check() {
        this.paint();
        if (!this.askValue || this.agreed || this.cap - this.effective <= 0) return;
        const yes = await confirmSheet(this.titleValue, { text: this.askValue, label: this.okValue, cancel: this.cancelValue });
        if (yes) {
            this.agreed = true;
            return;
        }
        this.pinned = false;
        this.paint();
    }

    paint(from = null) {
        const cap = this.cap;
        this.lastCap = cap;
        const cost = this.cost;
        const rest = cap - cost;
        const car = this.effective;
        const shown = Math.max(cost, Math.min(cap, car));
        const link = Math.max(0, cap - car);
        if (from !== 'car') this.carTarget.value = nums(car);
        if (from !== 'link') this.linkTarget.value = nums(link);
        if (this.hasPctTarget && from !== 'pct') this.pctTarget.value = String(rest > 0 ? Math.round(link / rest * 100) : 0);
        this.hiddenTarget.value = car;
        if (this.freeValue) {
            // Не тронули — в форму не идёт: сделка возьмёт умолчание, «Отдать другому» — счёт прежней (`CarryDeal`).
            this.hiddenTarget.disabled = !this.pinned;
            const scheme = this.scheme;
            this.element.hidden = scheme !== 'ros' && scheme !== 'prime';
        }
        this.warn(this.over && car > cap ? `Не больше ${rub(cap)}: сумма сделки${cap < this.sumNow ? ' минус вознаграждение и наличные' : ''}` : null);
        if (this.hasRestTarget) this.restTarget.textContent = nums(Math.max(0, rest));
        if (this.hasCarLabelTarget) this.carLabelTarget.textContent = `Счёт ${this.ros ? 'Р.О.С.' : 'ПРАЙМ'}`;
        const p = rest > 0 ? (shown - cost) / rest * 100 : 0;
        this.barTarget.hidden = rest <= 0;
        this.barTarget.style.setProperty('--p', `${p}%`);
        if (from !== 'range') this.rangeTarget.value = String(Math.round(p));
        this.carTextTargets.forEach((el) => { el.textContent = `на счёт +${nums(shown - cost)}`; });
        this.linkTextTargets.forEach((el) => { el.textContent = `по ссылке ${nums(Math.max(0, cap - shown))}`; });
    }
}
