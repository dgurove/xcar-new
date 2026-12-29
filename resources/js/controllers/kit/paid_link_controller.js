import { Controller } from '@hotwired/stimulus';
import { rub, rubles } from '../../lib/money';

// Шторка «Деньги сделки» при оплаченном подборе (`x-deal.money-lock`, `Deal::paidLinkOnly`): вписали счёт за ТС —
// вознаграждение сразу пересчитано, как его посчитает сервер: сумма сделки − наличные − оплаченный подбор − счёт.
export default class extends Controller {
    static targets = ['car', 'reward'];
    static values = { base: Number };

    connect() { this.paint(); }

    paint() {
        const car = rubles(this.carTarget.value) || 0;
        const reward = this.baseValue - car;
        this.rewardTarget.textContent = reward < 0 ? 'меньше нуля' : rub(reward);
        this.rewardTarget.classList.toggle('text-danger', reward < 0);
    }
}
