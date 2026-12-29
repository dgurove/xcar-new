import { Controller } from '@hotwired/stimulus';
import { nums, rub, rubles } from '../../lib/money';

// Деньги при вознаграждении менеджеру: поле с разделителями (на сервер — число) и суммы,
// пересчитанные на месте. ours — услуги подбора (разница минус вознаграждение), due —
// сколько платят нам (база минус вознаграждение; в минус — ноль: выплат менеджеру нет, 18.11.2026).
// price — цену вписывают тут же («Отдать» без подтверждения):
// разница и «нам остаётся» идут за ней, не выше закупочной — форма переспрашивает и шлёт согласие loss. costDisplay —
// закупочную менеджера вписывает админ при принятии (28.10.2026): разница, взаимозачёт и согласие loss идут за ней.
// Вознаграждение — ползунком, суммой или процентом от разницы (16.11.2026, `reward_controller`): разницу ему отдаёт
// shareMargin, доля менеджера `users.deal_share` — предзаполнением куска.
export default class extends Controller {
    static targets = ['display', 'amount', 'ours', 'due', 'oursOnly', 'dkpOnly', 'ownerDisplay', 'ownerAmount', 'offset', 'payee', 'price', 'margin', 'loss', 'costDisplay', 'costAmount', 'vatRow', 'hint'];
    static values = { margin: Number, base: Number, amount: Number, cost: Number };

    connect() {
        if (this.hasVatRowTarget) this.vatGate(this.vatAsks() !== null);
        this.input();
    }

    // НДС поставщика не указан — строка «С НДС | Без НДС» над схемой (04.12.2026, `money-form` `vatAsk`): ответ ставит схему по
    // умолчанию для него (`data-scheme-vat` / `-novat`), пока схему не выбирали руками, и переспросы «Точно?» схем.
    // «Неизвестен» (07.12.2026) — схема и переспросы по самому предложению; пока ответа нет, форма `is-vat-wait` и кнопки неактивны.
    vat() {
        const yes = this.vatAsks();
        this.vatGate(yes !== null);
        if (yes === null || this.schemePicked) return;
        const want = this.vatRowTarget.dataset[yes === 'unknown' ? 'schemeUnknown' : yes ? 'schemeVat' : 'schemeNovat'];
        const radio = this.element.querySelector(`input[name=scheme][value="${want}"]`);
        if (radio) radio.checked = true;
        this.scheme();
    }

    vatGate(answered) {
        this.element.classList.toggle('is-vat-wait', !answered);
        this.element.querySelectorAll('button[type=submit]').forEach((b) => { b.disabled = !answered; });
    }

    vatAsks() {
        const picked = this.element.querySelector('input[name=supplier_vat]:checked');
        if (!picked) return null;
        const yes = picked.value === 'unknown' ? 'unknown' : Number(picked.value) > 0;
        this.element.querySelectorAll('input[name=scheme]').forEach((el) => {
            const ask = yes === 'unknown' ? el.dataset.askUnknown : yes ? el.dataset.askVat : el.dataset.askNovat;
            if (ask) el.dataset.ask = ask; else delete el.dataset.ask;
        });
        return yes;
    }

    money(v) {
        const kopecks = Math.round(Math.abs(v) * 100) % 100 !== 0;
        return rub(v, kopecks ? 2 : 0);
    }

    // «За ТС платят»: ПРАЙМ — разница; ДКП и страховой — сколько им, нам — подбор (05.10.2026).
    // Схема, где покупатель платит не нам (ДКП, страховой): сумма ему, нам — подбор.
    get dkp() {
        return this.element.querySelector('input[name=scheme]:checked')?.dataset.selection === '1';
    }

    scheme(event) {
        if (event) this.schemePicked = true;
        const picked = this.element.querySelector('input[name=scheme]:checked');
        if (this.hasPayeeTarget && picked?.dataset.payee) this.payeeTarget.textContent = picked.dataset.payee;
        // Кто кому платит — серой строкой под сегментом схемы (18.12.2026, `DealScheme::hint`).
        if (this.hasHintTarget) this.hintTarget.textContent = picked?.dataset.hint ?? '';
        this.oursOnlyTargets.forEach((el) => { el.hidden = this.dkp; });
        this.dkpOnlyTargets.forEach((el) => { el.hidden = !this.dkp; });
        this.input();
    }

    input() {
        if (this.hasCostDisplayTarget) this.cost();
        const priced = this.hasPriceTarget ? this.price() : true;
        if (this.hasCostDisplayTarget && !this.hasPriceTarget) this.guard(this.amountValue);
        this.shareMargin(priced);
        this.sums();
        if (!priced) {
            if (this.hasOursTarget) this.oursTarget.textContent = '';
            if (this.hasMarginTarget) this.marginTarget.textContent = '';
        }
    }

    // Разница — куску вознаграждения (`reward_controller`, 16.11.2026): ползунок и процент идут за ней. Цены ещё нет —
    // разницы тоже.
    shareMargin(priced) {
        const el = this.element.querySelector('[data-controller~="reward"]');
        // Своей разницы у формы нет (выплата гаража) — у куска она с сервера.
        if (!el || (!this.hasPriceTarget && !this.hasCostDisplayTarget && this.element.dataset.commissionMarginValue === undefined)) return;
        const known = priced && this.element.dataset.commissionMarginValue !== undefined;
        if (!known) {
            if (el.hasAttribute('data-reward-margin-value')) el.removeAttribute('data-reward-margin-value');
            return;
        }
        const m = String(this.marginValue);
        if (el.dataset.rewardMarginValue !== m) el.dataset.rewardMarginValue = m;
    }

    // Цена вписана здесь: от неё разница, а цена не выше закупочной — вопрос перед отправкой и согласие loss.
    price() {
        const p = rubles(this.priceTarget.value);
        this.amountValue = p ?? 0;
        if (this.hasCostValue) {
            this.marginValue = (p ?? 0) - this.costValue;
            if (this.hasMarginTarget) {
                this.marginTarget.textContent = this.money(this.marginValue);
                this.marginTarget.classList.toggle('text-danger', this.marginValue < 0);
            }
            this.guard(p);
        }

        return p !== null;
    }

    // Закупочная менеджера полем: пусто — закупочной нет, разницы тоже.
    cost() {
        const typed = rubles(this.costDisplayTarget.value);
        this.costDisplayTarget.value = typed === null ? '' : nums(typed);
        this.costAmountTarget.value = typed === null ? '' : typed;
        if (typed === null) {
            delete this.element.dataset.commissionCostValue;
            delete this.element.dataset.commissionMarginValue;
            if (this.hasMarginTarget) this.marginTarget.textContent = '';
            return;
        }
        this.costValue = typed;
        if (this.hasPriceTarget) return;
        this.marginValue = this.amountValue - typed;
        if (this.hasMarginTarget) {
            this.marginTarget.textContent = this.money(this.marginValue);
            this.marginTarget.classList.toggle('text-danger', this.marginValue < 0);
        }
    }

    // Цена не выше закупочной — вопрос перед отправкой и согласие loss.
    guard(p) {
        const minus = this.hasCostValue && p !== null && p <= this.costValue;
        if (this.hasLossTarget) this.lossTarget.value = minus ? '1' : '';
        if (minus) {
            this.element.dataset.turboConfirm = `${this.hasPriceTarget ? 'Отдать' : 'Принять'} за ${rub(p)} при закупочной ${rub(this.costValue)}?`;
            this.element.dataset.turboConfirmText = this.costValue > p ? `Это на ${rub(this.costValue - p)} ниже закупочной` : 'Наценки нет';
        } else {
            delete this.element.dataset.turboConfirm;
            delete this.element.dataset.turboConfirmText;
        }
    }

    sums() {
        const typed = rubles(this.displayTarget.value);
        const value = typed ?? 0;
        this.displayTarget.value = typed === null ? '' : nums(value);
        this.amountTarget.value = typed === null ? '' : value;
        if (this.hasOwnerDisplayTarget) {
            const ownerTyped = rubles(this.ownerDisplayTarget.value);
            const owner = ownerTyped ?? 0;
            this.ownerDisplayTarget.value = ownerTyped === null ? '' : nums(owner);
            this.ownerAmountTarget.value = ownerTyped === null ? '' : owner;
            const offset = this.hasCostValue ? this.costValue - owner : 0;
            if (this.hasOffsetTarget) this.offsetTarget.textContent = owner && offset > 0 ? 'Взаимозачёт ' + this.money(offset) : '';
            if (this.dkp && this.hasOursTarget) {
                const ours = this.amountValue - owner - value;
                this.oursTarget.textContent = this.money(ours);
                this.oursTarget.classList.toggle('text-danger', ours < 0);
                return;
            }
        }
        if (this.hasOursTarget && this.hasMarginValue) {
            const ours = this.marginValue - value;
            this.oursTarget.textContent = this.money(ours);
            this.oursTarget.classList.toggle('text-danger', ours < 0);
        }
        if (this.hasDueTarget && this.hasBaseValue) {
            this.dueTarget.textContent = this.money(Math.max(0, this.baseValue - value));
        }
    }
}
