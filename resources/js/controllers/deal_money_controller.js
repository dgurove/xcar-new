import { Controller } from '@hotwired/stimulus';
import { nums, rubles } from '../lib/money';

// Окно денег сделки, вариант Г (04.12.2026, `x-deal.money-sheet`): полоса «что кому» и подписи её концов по ходу ввода.
// car — ПРАЙМ / Р.О.С.: всего — цена сделки, счёт — поле `car_price` (`invoice_split_controller`), ссылка — остаток;
// payee — страховой напрямую или владельцу: ему сумма, нам подбор ссылкой; garage — счёт вписан, вознаграждение сверху, всего = их сумма.
// Вознаграждение не назначено — что не поделено, светлой долей.
export default class extends Controller {
    static targets = ['invoice', 'reward', 'split', 'left', 'right', 'segCost', 'segCar', 'segLink', 'segMgr', 'segCash', 'segRest'];
    static values = { mode: String, cost: Number, amount: Number, owner: Number, fee: Boolean, seller: String, ros: Boolean, spent: Number };

    connect() {
        this.paint();
    }

    field(name) {
        return this.element.querySelector(`[name="${name}"]`);
    }

    num(name) {
        return rubles(this.field(name)?.value);
    }

    hint({ params }) {
        const input = this.rewardTarget.querySelector('input:not([type=hidden])') ?? this.rewardTarget;
        input.value = nums(params.sum);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // Пересчёт после своих обработчиков поля (разряды, счёт и ссылка).
    paint() {
        requestAnimationFrame(() => this.draw());
    }

    draw() {
        const cost = this.costValue;
        const reward = this.feeValue ? this.num('commission') : 0;
        const cash = this.num('cash_part') ?? 0;
        let parts;
        let left;
        let right;
        if (this.modeValue === 'garage') {
            const invoice = this.num('invoice') ?? 0;
            parts = { cost: Math.min(cost, invoice), car: Math.max(0, invoice - cost), mgr: reward ?? 0 };
            left = invoice ? ['Счёт ' + this.sellerValue, invoice] : null;
            right = invoice ? ['Всего', invoice + (reward ?? 0)] : null;
        } else {
            const total = this.num('amount') ?? this.amountValue;
            const base = this.modeValue === 'payee' ? this.ownerValue : cost;
            const rest = Math.max(0, total - base - cash - (reward ?? 0));
            if (reward === null && this.feeValue) {
                parts = { cost: base, rest: Math.max(0, total - base - cash), cash };
                left = ['Не поделено', Math.max(0, total - base - cash)];
                right = ['Менеджеру', null];
            } else if (this.modeValue === 'payee') {
                parts = { cost: base, link: rest, mgr: reward ?? 0 };
                left = ['Подбор по ссылке', rest];
                right = ['Менеджеру', reward ?? 0];
            } else {
                // Счёт — поле деления (`car_price`); его нет — умолчание: Р.О.С. — закупочная, ПРАЙМ — всё, кроме вознаграждения и наличных.
                const car = Number(this.field('car_price')?.value) || (this.rosValue ? base : total - (reward ?? 0) - cash - this.spentValue);
                parts = { cost: base, car: Math.max(0, car - base), link: Math.max(0, total - (reward ?? 0) - cash - this.spentValue - car), mgr: (reward ?? 0) + this.spentValue, cash };
                left = ['Счёт ' + this.sellerValue, car];
                right = ['Менеджеру', (reward ?? 0) + this.spentValue];
            }
        }
        if (this.hasSplitTarget) this.splitTarget.hidden = this.modeValue === 'car' && this.feeValue && reward === null;
        const seg = { cost: this.segCostTarget, car: this.segCarTarget, link: this.segLinkTarget, mgr: this.segMgrTarget, cash: this.segCashTarget, rest: this.segRestTarget };
        for (const [key, el] of Object.entries(seg)) {
            const sum = parts[key] ?? 0;
            el.hidden = !(sum > 0) && key !== 'cost';
            if (key !== 'cost') el.style.flexGrow = String(sum);
        }
        this.leftTarget.innerHTML = this.end(left);
        this.rightTarget.innerHTML = this.end(right);
    }

    end(part) {
        if (!part) return '';
        const [label, sum] = part;
        const value = sum === null ? '' : ` <b class="nums">${nums(sum)}</b>`;
        return `<span class="text-ink-muted">${label}</span>${value}`;
    }
}
