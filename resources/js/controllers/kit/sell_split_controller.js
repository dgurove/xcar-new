import { Controller } from '@hotwired/stimulus';
import { nums, rub, rubles } from '../../lib/money';
import { garageReward } from '../../lib/garage-share';

// Расчёт продажи гаражной Совкомбанка по ходу набора цены (`garage.cars.sell-split`, 12.11.2026, владелец: считали на
// калькуляторе в WhatsApp). Строки стоят сразу — до цены тусклое «—», шторка не растёт; после ошибки цены пересчитываются
// из поля при подключении. Цифры те же, что запишет сервер (`Deal::sellSplit`, `MarkGarageSold`). Поле вознаграждения с
// тумблером «в сумме» (`garage.cars.sell-fee`, 04.12.2026): в сумме — доля навара (менеджеру поле только её показывает,
// сотрудник может вписать своё), к оплате — сумма минус она; сверху — вписанное или 0, к оплате — вся сумма.
export default class extends Controller {
    static targets = ['price', 'reward', 'fee', 'side', 'payable', 'rest', 'restLabel'];
    static values = { cost: Number, spent: Number, share: Number, paid: Number };

    connect() {
        this.update();
    }

    update() {
        const p = this.hasPriceTarget ? rubles(this.priceTarget.value) : null;
        const onTop = this.hasSideTarget && !this.sideTarget.checked;
        const share = p ? garageReward(p - this.costValue, this.spentValue, this.shareValue) : null;
        const typed = this.fee(onTop, share);
        const reward = p ? (onTop ? (typed ?? 0) : (typed ?? share)) : null;
        const payable = p ? (onTop ? p : p - reward) : null;
        if (this.hasRewardTarget) {
            const sign = this.rewardTarget.dataset.sign ?? '';
            this.show(this.rewardTarget, p ? `${sign}${rub(reward)}` : null);
            // Вознаграждение менеджеру — зелёным, пока есть число; «—» — тусклым.
            if (sign) this.rewardTarget.classList.toggle('profit-sum', Boolean(p));
        }
        this.show(this.payableTarget, p ? rub(payable) : null);
        if (!this.hasRestTarget) return;
        const rest = p ? payable - this.paidValue : null;
        const done = rest !== null && Math.abs(rest) < 1;
        this.restLabelTarget.textContent = done ? 'Всё оплачено' : rest !== null && rest < 0 ? 'Переплата' : 'Осталось оплатить';
        this.restLabelTarget.classList.toggle('text-open', done);
        this.show(this.restTarget, rest === null ? null : done ? '' : rub(Math.abs(rest)));
    }

    // Поле вознаграждения: менеджеру в сумме — только его доля (не правится), сверху — своё; сотруднику в сумме пусто — доля.
    fee(onTop, share) {
        if (!this.hasFeeTarget) return null;
        const input = this.feeTarget;
        const mine = input.dataset.mine !== undefined;
        const locked = mine && !onTop;
        if (locked) input.value = share === null ? '' : nums(share);
        else if (input.readOnly) input.value = '';
        input.readOnly = locked;
        input.classList.toggle('text-ink-muted', locked);
        input.placeholder = onTop ? 'не указано' : (share === null ? 'по доле' : `по доле ${nums(share)}`);

        return locked ? null : rubles(input.value);
    }

    show(el, text) {
        el.textContent = text ?? '—';
        el.classList.toggle('text-ink-dim', text === null);
    }
}
