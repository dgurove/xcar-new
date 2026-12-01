import { Controller } from '@hotwired/stimulus';
import { nums, rubles } from '../lib/money';

// Наценка условия B2B (01.12.2026, владелец выбрал макет А; затем: «не дропдауном, а просто в окне, как в макете», «шкалы не
// хватает — не кликабельной, для наглядности над строками»). Сверху — шкала только для показа (те же классы, что у
// `x-offer.floor-rules`, ширины по корню от суммы), ниже — диапазоны строками («500 000 – 2 000 000 ₽   +10 %»), нажатие выбирает
// строку, правка — отдельной карточкой под списком: «До», «Наценка» («10 %» или «50 000» — знак сам) и «Убрать диапазон».
// В форму — одно скрытое поле JSON [[до, ₽, %], …], порядок и проверку делает сервер (`Pricing::clean`).

const short = (v) => (v >= 1_000_000 ? `${String(+(v / 1_000_000).toFixed(2)).replace('.', ',')} млн` : v >= 1000 ? `${Math.round(v / 1000)} тыс` : String(v));
const chev = '<svg class="rules-chev size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';

export default class extends Controller {
    static targets = ['input', 'list', 'bar', 'edges', 'edit'];
    static values = { rules: Array };

    connect() {
        this.rows = (this.rulesValue.length ? this.rulesValue : [[null, 0, 0]]).map(([below, add, pct]) => ({ below, pct: !!pct, amount: pct || add || 0 }));
        this.picked = null;
        this.render();
    }

    label(i) {
        const last = this.rows.length - 1;
        const from = i > 0 ? this.rows[i - 1].below : null;
        const to = this.rows[i].below;
        if (last === 0) return 'Любая оценка';
        if (i === last) return `от ${nums(from ?? 0)} ₽`;
        if (i === 0) return `до ${nums(to ?? 0)} ₽`;
        return `${nums(from ?? 0)} – ${nums(to ?? 0)} ₽`;
    }

    value(r) {
        return r.pct ? `+${String(r.amount).replace('.', ',')} %` : `+${nums(r.amount)} ₽`;
    }

    render() {
        this.listTarget.innerHTML = this.rows.map((r, i) => `
            <button type="button" class="row text-left rules-item" data-index="${i}" data-action="rules-rows#pick" aria-pressed="${this.picked === i}">
                <span class="min-w-0 flex-1" data-label>${this.label(i)}</span>
                <span class="nums" data-value>${this.value(r)}</span>${chev}
            </button>`).join('');
        this.renderEdit();
        this.refresh();
    }

    renderEdit() {
        const i = this.picked;
        const r = i === null ? null : this.rows[i];
        this.editTarget.hidden = !r;
        if (!r) return;
        const last = this.rows.length - 1;
        this.editTarget.innerHTML = `
            <p class="rules-edit-title" data-title></p>
            <div class="fields">
                ${i === last ? '' : `<div class="field"><label class="field-label" for="rules-below">До, ₽</label><input id="rules-below" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" data-controller="digits" data-action="input->digits#format input->rules-rows#change" data-key="below" value="${r.below ? nums(r.below) : ''}"></div>`}
                <div class="field"><label class="field-label" for="rules-amount">Наценка</label><input id="rules-amount" type="text" inputmode="decimal" autocomplete="off" class="field-input nums" placeholder="50 000 или 10 %" data-action="input->rules-rows#change" data-key="amount" value="${r.pct ? `${String(r.amount).replace('.', ',')} %` : nums(r.amount)}"></div>
            </div>
            ${this.rows.length > 1 ? '<button type="button" class="rules-remove" data-action="rules-rows#remove">Убрать диапазон</button>' : ''}`;
    }

    // Подписи строк, заголовок правки, шкала и скрытое поле — без перерисовки полей: курсор остаётся на месте.
    refresh() {
        this.listTarget.querySelectorAll('.rules-item').forEach((el, i) => {
            el.querySelector('[data-label]').textContent = this.label(i);
            el.querySelector('[data-value]').textContent = this.value(this.rows[i]);
            el.setAttribute('aria-pressed', String(this.picked === i));
        });
        const title = this.editTarget.querySelector('[data-title]');
        if (title && this.picked !== null) title.textContent = `Правка строки «${this.label(this.picked)}»`;
        this.scale();
        this.sync();
    }

    // Шкала только для показа: сегмент на диапазон, ширины по корню от суммы (как у `floor_rules_controller`).
    scale() {
        const last = this.rows.length - 1;
        const edges = this.rows.slice(0, -1).map((r) => r.below || 0);
        const max = Math.max((edges.at(-1) ?? 0) * 2.2, 1_000_000);
        const at = (v) => Math.min(1, Math.sqrt(Math.max(0, v) / max));
        const width = this.barTarget.clientWidth || 300;
        const bounds = [0, ...edges, null];
        this.barTarget.replaceChildren(...this.rows.map((r, i) => {
            const left = at(bounds[i]);
            const right = i === last ? 1 : at(bounds[i + 1]);
            const seg = document.createElement('div');
            seg.className = 'floor-scale-seg';
            seg.classList.toggle('is-picked', i === this.picked);
            seg.style.left = `${left * 100}%`;
            seg.style.width = `${Math.max(0, right - left) * 100}%`;
            const text = r.pct ? `+${String(r.amount).replace('.', ',')} %` : `+${short(r.amount)}`;
            if ((right - left) * width > text.length * 7 + 16) seg.textContent = text;
            return seg;
        }));
        this.edgesTarget.replaceChildren(...edges.map((b) => {
            const s = document.createElement('span');
            s.textContent = short(b);
            s.style.left = `${at(b) * 100}%`;
            return s;
        }));
    }

    index(e) {
        return Number(e.currentTarget.closest('.rules-item')?.dataset.index ?? this.picked);
    }

    pick(e) {
        const i = this.index(e);
        this.picked = this.picked === i ? null : i;
        this.renderEdit();
        this.refresh();
        this.editTarget.querySelector('input')?.focus();
    }

    change(e) {
        const r = this.rows[this.picked];
        const raw = e.currentTarget.value;
        if (e.currentTarget.dataset.key === 'below') {
            r.below = rubles(raw) || null;
        } else {
            r.pct = raw.includes('%');
            r.amount = r.pct ? (Number(raw.replace(',', '.').replace(/[^\d.]/g, '')) || 0) : (rubles(raw) ?? 0);
        }
        this.refresh();
    }

    add() {
        const last = this.rows.length - 1;
        const prev = this.rows[last - 1]?.below ?? 0;
        this.rows.splice(last, 0, { below: prev ? prev * 2 : 500000, pct: this.rows[last].pct, amount: this.rows[last].amount });
        this.picked = last;
        this.render();
        this.editTarget.querySelector('input')?.focus();
    }

    remove() {
        this.rows.splice(this.picked, 1);
        this.picked = null;
        this.render();
    }

    sync() {
        const last = this.rows.length - 1;
        this.inputTarget.value = JSON.stringify(this.rows.map((r, i) => [i === last ? null : r.below, r.pct ? 0 : r.amount, r.pct ? r.amount : 0]));
    }
}
