import { Controller } from '@hotwired/stimulus';
import { nums, rubles } from '../../lib/money';
import { ceilThousand } from '../../lib/floor';

// Шторка «Переоценка» (28.10.2026, `x-offer.reprice`): по каждому, кто подтвердил, и по сделке — «Оставить | Обновить |
// Спросить» в любую сторону (03.11.2026, владелец: спрашивать менеджера — только решением админа); с 07.12.2026 отмечено
// сразу: упала — «Оставить», выросла — «Спросить» (`x-offer.reprice`); «Применить» живая, когда решено по всем. Новая цена правится — «→ N» и «станет ниже закупочной» идут за ней.
// «Всем оставить / обновить / спросить» — одним нажатием (недоступное у строки не трогается).
export default class extends Controller {
    static targets = ['price', 'asking', 'askingLoss', 'min', 'show', 'row', 'to', 'loss', 'submit', 'reward', 'rewardBox', 'amountBox', 'dealAmount'];
    static values = { publish: Number, share: { type: Number, default: 0.6 } };

    connect() {
        this.update();
    }

    get price() {
        return rubles(this.priceTarget.value);
    }

    // Чип правила переоценки («+50 000» / «+5%» к оценочной из письма) — закупочная в поле.
    pick({ params: { price } }) {
        this.priceTarget.value = nums(price);
        this.priceTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    all({ params: { choice } }) {
        for (const row of this.rowTargets) {
            // «Спросить» у того, кто разницы не видит, нет — ему «Обновить»: сервер так и сделал бы.
            const input = row.querySelector(`input[type=radio][value="${choice}"]:not(:disabled)`)
                ?? (choice === 'ask' ? row.querySelector('input[type=radio][value="update"]:not(:disabled)') : null);
            if (input) input.checked = true;
        }
        this.update();
    }

    // Разница вознаграждения (16.11.2026, `x-deal.reward-split`): цена сделки минус закупочная — новая при «Обновить»,
    // иначе прежняя; ползунок и процент идут за ней.
    rewardMargin(price, typed = null) {
        if (!this.hasRewardBoxTarget) return;
        const box = this.rewardBoxTarget;
        const el = box.querySelector('[data-controller~="reward"]');
        if (!el || !Number(box.dataset.amount)) return;
        const update = this.element.querySelector('input[name="deal"]:checked')?.value === 'update';
        const cost = update && price ? price : Number(box.dataset.cost);
        const m = String((update && typed ? typed : Number(box.dataset.amount)) - cost);
        if (el.dataset.rewardMarginValue !== m) el.dataset.rewardMarginValue = m;
    }

    update() {
        const price = this.price;
        this.toTargets.forEach((el) => { el.textContent = price ? nums(price) : '—'; });
        let ready = Boolean(price);
        // «Обновить» по сделке — поле новой суммы сделки (16.12.2026); вписанная сумма — вместо прежней в проверке «в минус».
        const dealUpdate = this.element.querySelector('input[name="deal"]:checked')?.value === 'update';
        if (this.hasAmountBoxTarget) this.amountBoxTarget.hidden = !dealUpdate;
        const typed = dealUpdate && this.hasDealAmountTarget ? rubles(this.dealAmountTarget.value) : null;
        for (const row of this.rowTargets) {
            const picked = row.querySelector('input[type=radio]:checked');
            if (!picked) ready = false;
            const own = this.hasDealAmountTarget && row.contains(this.dealAmountTarget);
            const amount = (own && typed) || Number(row.dataset.amount) || 0;
            const loss = row.querySelector('[data-reprice-target="loss"]');
            const under = picked && picked.value !== 'keep' && price && amount && amount <= price;
            // Владелец 04.11.2026: «пиши не „станет ниже закупочной“, а „закупочная станет выше цены продажи“».
            if (loss) {
                loss.hidden = !under;
                loss.textContent = under ? (price > amount ? `Закупочная станет выше цены продажи на ${nums(price - amount)}` : 'Закупочная станет равна цене продажи') : '';
            }
        }
        // Цена продажи не выше новой закупочной — словом под полем.
        if (this.hasAskingTarget && this.hasAskingLossTarget) {
            const asking = rubles(this.askingTarget.value);
            const low = Boolean(asking && price && asking <= price);
            this.askingLossTarget.hidden = !low;
            this.askingLossTarget.textContent = low ? (asking < price ? `Цена продажи ниже новой закупочной на ${nums(price - asking)}` : 'Цена продажи равна новой закупочной') : '';
        }
        // Пустая минимальная — серой подсказкой, как в «Ценах» (`Offer::minBid`): заявленная (пустая — новая закупочная вверх до
        // тысячи) плюс доля разницы до цены продажи.
        if (this.hasMinTarget) {
            const asking = this.hasAskingTarget ? rubles(this.askingTarget.value) : null;
            const from = this.publishValue || (price ? ceilThousand(price) : null);
            const min = asking && from && asking > from ? Math.round((from + (asking - from) * this.shareValue) / 1000) * 1000 : asking;
            this.minTarget.placeholder = min ? nums(min) : '';
        }
        this.rewardMargin(price, typed);
        // «Пока думает — показать всем» — только когда по сделке выбрано «Спросить».
        if (this.hasShowTarget) {
            this.showTarget.hidden = this.element.querySelector('input[name="deal"]:checked')?.value !== 'ask';
        }
        if (this.hasSubmitTarget) this.submitTarget.disabled = !ready;
    }
}
