import { Controller } from '@hotwired/stimulus';
import { nums, rosCar, rubles } from '../../lib/money';
import { garageReward } from '../../lib/garage-share';

// Окно денег сделки, вариант Г (04.12.2026, `x-deal.money-sheet`): полоса «что кому» и подписи её концов по ходу ввода.
// Сумма сделки — строкой (`sum` значением) или полем `sum`; вознаграждение — в сумме или сверху (тумблер `reward_in_sum`,
// `x-deal.reward-side`): всего = сумма + вознаграждение сверху. car — ПРАЙМ / Р.О.С.: счёт — поле `car_price`
// (`invoice_split_controller`), ссылка — остаток; payee — страховой напрямую или владельцу: ему сумма, нам подбор ссылкой;
// garage — счёт и договор одним счётом: сумма минус вознаграждение в сумме и наличные.
// Вознаграждение в сумме не назначено — что не поделено, светлой долей; сверху пустое — 0, «не указано».
export default class extends Controller {
    static targets = ['reward', 'side', 'hint', 'shareChip', 'split', 'left', 'right', 'segCost', 'segCar', 'segLink', 'segMgr', 'segCash', 'segRest', 'sumBox'];
    static values = { mode: String, cost: Number, sum: Number, top: Boolean, cash: Number, owner: Number, fee: Boolean, seller: String, ros: Boolean, step: { type: Number, default: 50000 }, spent: Number,
        share: Number, garageSpent: Number };

    connect() {
        this.paint();
    }

    // Ответ «Кому платит» морфит открытое окно по новой схеме (20.12.2026, `DealController::moneyDone`): режим, закупочная,
    // продавец — новые, полоса и подписи перерисовываются.
    modeValueChanged() { this.paint(); }
    costValueChanged() { this.paint(); }
    ownerValueChanged() { this.paint(); }
    sellerValueChanged() { this.paint(); }
    rosValueChanged() { this.paint(); }

    field(name) {
        return this.element.querySelector(`[name="${name}"]:not([type=hidden])`) ?? this.element.querySelector(`[name="${name}"]`);
    }

    num(name) {
        return rubles(this.field(name)?.value);
    }

    // «Сумма сделки ›» — поле на месте строки (11.12.2026, `x-deal.money-sheet`): до нажатия поле закрыто и в форму не идёт.
    editSum(event) {
        event.currentTarget.hidden = true;
        this.sumBoxTarget.hidden = false;
        this.sumBoxTarget.disabled = false;
        const input = this.sumBoxTarget.querySelector('input[name="sum"]:not([type=hidden])') ?? this.sumBoxTarget.querySelector('input');
        input?.focus();
        input?.select?.();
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

    get onTop() {
        return this.hasSideTarget ? !this.sideTarget.checked : this.topValue;
    }

    draw() {
        const cost = this.costValue;
        const onTop = this.onTop;
        const typed = this.feeValue ? this.num('commission') : 0;
        const reward = onTop ? (typed ?? 0) : typed;
        const field = this.field('cash_part');
        const cash = field ? (rubles(field.value) ?? 0) : this.cashValue;
        const sum = this.field('sum') ? (this.num('sum') ?? 0) : this.sumValue;
        // Шкала вознаграждения (вариант Б, 11.12.2026): в сумме — доля разницы суммы и закупочной (страховой напрямую и ДКП собственнику —
        // суммы страховой или собственнику), сверху — одно поле (разница 0).
        const bar = this.element.querySelector('[data-controller~="reward"]');
        const margin = String(onTop ? 0 : Math.max(0, sum - (this.modeValue === 'payee' ? this.ownerValue : cost)));
        if (bar && bar.dataset.rewardMarginValue !== margin) bar.dataset.rewardMarginValue = margin;
        const total = sum + (onTop ? reward : 0);
        const reward0 = reward ?? 0;
        this.placeholder(onTop);
        this.chip(onTop, sum);
        let parts;
        let left;
        let right;
        const mgr = onTop ? ['Всего', total] : ['Менеджеру', reward0 + this.spentValue];
        if (reward === null && this.feeValue) {
            // В сумме, не назначено: делить нечего.
            const base = this.modeValue === 'payee' ? this.ownerValue : cost;
            parts = { cost: Math.min(base, sum), rest: Math.max(0, sum - base - cash), cash };
            left = ['Не поделено', Math.max(0, sum - base - cash)];
            right = ['Менеджеру', null];
        } else if (this.modeValue === 'garage') {
            const invoice = Math.max(0, total - reward0 - cash);
            parts = { cost: Math.min(cost, invoice), car: Math.max(0, invoice - cost), mgr: reward0, cash };
            left = sum ? ['Счёт ' + this.sellerValue, invoice] : null;
            right = sum ? mgr : null;
        } else if (this.modeValue === 'payee') {
            const base = this.ownerValue;
            const rest = Math.max(0, total - base - cash - reward0);
            parts = { cost: base, link: rest, mgr: reward0, cash };
            left = ['Подбор по ссылке', rest];
            right = mgr;
        } else {
            // Счёт — поле деления (`car_price`); его нет — умолчание: Р.О.С. — закупочная вверх до шага (`rosCar`), ПРАЙМ — всё, кроме вознаграждения и наличных.
            const free = total - reward0 - cash - this.spentValue;
            const car = Number(this.field('car_price')?.value) || (this.rosValue ? rosCar(cost, free, this.stepValue) : free);
            parts = { cost, car: Math.max(0, car - cost), link: Math.max(0, free - car), mgr: reward0 + this.spentValue, cash };
            left = ['Счёт ' + this.sellerValue, car];
            right = mgr;
        }
        if (this.hasSplitTarget) this.splitTarget.hidden = this.modeValue === 'car' && this.feeValue && reward === null;
        const seg = { cost: this.segCostTarget, car: this.segCarTarget, link: this.segLinkTarget, mgr: this.segMgrTarget, cash: this.segCashTarget, rest: this.segRestTarget };
        for (const [key, el] of Object.entries(seg)) {
            const part = parts[key] ?? 0;
            el.hidden = !(part > 0) && key !== 'cost';
            if (key !== 'cost') el.style.flexGrow = String(part);
        }
        this.leftTarget.innerHTML = this.end(left);
        this.rightTarget.innerHTML = this.end(right);
    }

    // В сумме пустое — «не назначено» (ждёт), сверху — «не указано» (0, на счёт не влияет).
    placeholder(onTop) {
        if (!this.hasRewardTarget) return;
        const input = this.rewardTarget.matches('input') ? this.rewardTarget : this.rewardTarget.querySelector('input:not([type=hidden])');
        // Шкала: 0 сверху показан пустым и уходит 0 — «не указано»; пусто — «не назначено».
        const hidden = this.element.querySelector('input[type=hidden][name="commission"]');
        if (input) input.placeholder = onTop && (!hidden || hidden.value !== '') ? 'не указано' : 'не назначено';
    }

    // Чип доли — только в сумме; у гаража Совкомбанка — от вписанной суммы, тем же правилом, что сервер (`garageReward`).
    chip(onTop, sum) {
        if (!this.hasHintTarget) return;
        this.hintTarget.hidden = onTop;
        if (!this.hasShareChipTarget) return;
        const fee = garageReward(sum - this.costValue, this.garageSpentValue, this.shareValue);
        this.shareChipTarget.hidden = !(sum > this.costValue);
        this.shareChipTarget.dataset.dealMoneySumParam = String(fee);
        this.shareChipTarget.textContent = `По доле ${100 - this.shareValue} %: ${nums(fee)}`;
    }

    end(part) {
        if (!part) return '';
        const [label, sum] = part;
        const value = sum === null ? '' : ` <b class="nums">${nums(sum)}</b>`;
        return `<span class="text-ink-muted">${label}</span>${value}`;
    }
}
